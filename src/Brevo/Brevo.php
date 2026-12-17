<?php

declare(strict_types=1);

namespace Lens\Bundle\LensApiBundle\Brevo;

use Brevo\Client\Api\ContactsApi;
use Brevo\Client\ApiException;
use Brevo\Client\Configuration;
use Brevo\Client\Model\CreateAttribute;
use Brevo\Client\Model\CreateContact;
use Brevo\Client\Model\UpdateAttribute;
use Brevo\Client\Model\UpdateContact;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Lens\Bundle\LensApiBundle\Entity\Company\DrivingSchool\DriversLicence;
use Lens\Bundle\LensApiBundle\Entity\Personal\Personal;
use Lens\Bundle\LensApiBundle\Repository\DealerRepository;
use Lens\Bundle\LensApiBundle\Repository\DriversLicenceRepository;
use SensitiveParameter;

use function count;

use const JSON_THROW_ON_ERROR;

class Brevo
{
    public const string DRIVERS_LICENCES_ATTRIBUTE = 'RIJBEWIJZEN';
    public const string DEALERS_ATTRIBUTE = 'DEALER';

    private const string NORMAL_ATTRIBUTE_CATEGORY = 'normal';

    private const int TIMEOUT_SECONDS = 30;

    private const int CONTACTS_PER_PAGE = 1000;

    private int $subscriberListId;

    /** @var array<string, string[]>|null */
    private ?array $multipleChoiceOptions = null;

    /** @var string[]|null */
    private ?array $driversLicenceLabels = null;

    /** @var string[]|null */
    private ?array $dealerLabels = null;

    private ?Client $client = null;

    public function __construct(
        #[SensitiveParameter]
        private readonly string $apikey,
        string|int $subscriberListId,
        private readonly DriversLicenceRepository $driversLicenceRepository,
        private readonly DealerRepository $dealerRepository,
    ) {
        $this->subscriberListId = (int)$subscriberListId;
    }

    public function isContact(Personal|string $email): bool
    {
        if ($email instanceof Personal) {
            $email = $email->emailContactMethod()?->value;
        }

        if (!$email) {
            return false;
        }

        try {
            $this->api()->getContactInfo($email);

            return true;
        } catch (Exception) {
        }

        return false;
    }

    /**
     * @throws ApiException on non-2xx response
     */
    public function createContact(Personal $personal): void
    {
        if (!($email = $personal->emailContactMethod()?->value)) {
            return;
        }

        $this->ensureCompanyAttributes();

        $createContact = new CreateContact()
            ->setEmail($email)
            ->setAttributes((object)[
                'FIRSTNAME' => $this->firstNameFromPersonal($personal),
                'LASTNAME' => $this->lastNameFromPersonal($personal),
                ...$this->companyAttributesFromPersonal($personal),
            ])
            // Allows invalid called contact creates to pass without a problem.
            ->setUpdateEnabled(true);

        $listData = $this->brevoListContexts($personal);
        $createContact->setListIds($listData['listIds']);

        $this->api()->createContact($createContact);
    }

    /**
     * @throws ApiException on non-2xx response
     */
    public function updateContact(Personal $personal, ?string $oldEmail = null): void
    {
        $email = $personal->emailContactMethod()?->value;
        if (!$email) {
            return;
        }

        $identifier = $oldEmail ?? $email;
        if (!$this->isContact($identifier)) {
            $this->createContact($personal);

            return;
        }

        $this->ensureCompanyAttributes();

        $this->api()->updateContact($this->updateContactFromPersonal($personal, $email), $identifier);
    }

    /**
     * @throws ApiException on non-2xx response
     */
    public function deleteContact(Personal|string $email): void
    {
        if ($email instanceof Personal) {
            $email = $email->emailContactMethod()?->value;
        }

        if (!$email) {
            return;
        }

        $this->api()->deleteContact($email);
    }

    /**
     * Overwrites the contact of each personal with one PUT, Brevo's batch endpoint ignores multiple-choice
     * attributes.
     *
     * A personal without a Brevo contact gets one when it allows email advertising, the same rule
     * UpdateBrevoListener keeps by deleting the contact when that permission is withdrawn.
     *
     * @param iterable<Personal> $personals
     *
     * @return int number of contacts updated or created
     *
     * @throws ApiException on non-2xx response other than 404
     * @throws GuzzleException when Brevo does not answer within the timeout
     */
    public function syncContacts(iterable $personals): int
    {
        $this->ensureCompanyAttributes();

        $synced = 0;
        foreach ($personals as $personal) {
            if (!($email = $personal->emailContactMethod()?->value)) {
                continue;
            }

            try {
                $this->api()->updateContact($this->updateContactFromPersonal($personal, $email), $email);
            } catch (ApiException $exception) {
                if (404 !== $exception->getCode()) {
                    throw $exception;
                }

                if (!$personal->canAdvertiseByEmail()) {
                    continue;
                }

                $this->createContact($personal);
            }

            ++$synced;
        }

        return $synced;
    }

    /**
     * @return string[] addresses that do not receive email campaigns
     *
     * @throws ApiException on non-2xx response
     */
    public function blocklistedEmails(): array
    {
        $emails = [];
        $offset = 0;

        do {
            $contacts = $this->request('/contacts', [
                'limit' => self::CONTACTS_PER_PAGE,
                'offset' => $offset,
                'sort' => 'asc',
            ])['contacts'] ?? [];

            foreach ($contacts as $contact) {
                if (($contact['emailBlacklisted'] ?? false) && !empty($contact['email'])) {
                    $emails[] = $contact['email'];
                }
            }

            $offset += self::CONTACTS_PER_PAGE;
        } while (self::CONTACTS_PER_PAGE === count($contacts));

        return $emails;
    }

    /**
     * @throws ApiException on non-2xx response
     */
    public function ensureCompanyAttributes(): void
    {
        $this->ensureMultipleChoiceAttribute(self::DRIVERS_LICENCES_ATTRIBUTE, $this->driversLicenceLabels());
        $this->ensureMultipleChoiceAttribute(self::DEALERS_ATTRIBUTE, $this->dealerLabels());
    }

    /**
     * @param string[] $options
     *
     * @throws ApiException on non-2xx response
     */
    private function ensureMultipleChoiceAttribute(string $name, array $options): void
    {
        $this->multipleChoiceOptions ??= $this->existingMultipleChoiceOptions();

        $existingOptions = $this->multipleChoiceOptions[$name] ?? null;
        if (null === $existingOptions) {
            $this->api()->createAttribute(
                new CreateAttribute()
                    ->setType(CreateAttribute::TYPE_MULTIPLE_CHOICE)
                    ->setMultiCategoryOptions($options),
                self::NORMAL_ATTRIBUTE_CATEGORY,
                $name,
            );

            $this->multipleChoiceOptions[$name] = $options;

            return;
        }

        $missingOptions = array_values(array_diff($options, $existingOptions));
        if (!$missingOptions) {
            return;
        }

        $this->api()->updateAttribute(
            new UpdateAttribute()->setMultiCategoryOptions($missingOptions),
            self::NORMAL_ATTRIBUTE_CATEGORY,
            $name,
        );

        $this->multipleChoiceOptions[$name] = [...$existingOptions, ...$missingOptions];
    }

    /**
     * @return array<string, string[]> options per attribute name
     *
     * @throws ApiException on non-2xx response
     */
    private function existingMultipleChoiceOptions(): array
    {
        $options = [];
        foreach ($this->request('/contacts/attributes')['attributes'] ?? [] as $attribute) {
            if (self::NORMAL_ATTRIBUTE_CATEGORY === $attribute['category']) {
                $options[$attribute['name']] = $attribute['multiCategoryOptions'] ?? [];
            }
        }

        return $options;
    }

    /**
     * @throws ApiException on non-2xx response
     */
    private function request(string $path, array $query = []): array
    {
        try {
            $response = $this->client()->request('GET', $this->api()->getConfig()->getHost().$path, [
                'headers' => [
                    'api-key' => $this->apikey,
                    'accept' => 'application/json',
                ],
                'query' => $query,
            ]);

            return json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        } catch (GuzzleException|JsonException $exception) {
            throw new ApiException($exception->getMessage(), (int)$exception->getCode());
        }
    }

    private function api(): ContactsApi
    {
        static $api;
        if (empty($api)) {
            $config = Configuration::getDefaultConfiguration()->setApiKey('api-key', $this->apikey);

            $api = new ContactsApi($this->client(), $config);
        }

        return $api;
    }

    private function client(): Client
    {
        return $this->client ??= new Client(['timeout' => self::TIMEOUT_SECONDS]);
    }

    private function updateContactFromPersonal(Personal $personal, string $email): UpdateContact
    {
        $listData = $this->brevoListContexts($personal);

        return new UpdateContact()
            ->setAttributes((object)[
                'EMAIL' => $email,
                'FIRSTNAME' => $this->firstNameFromPersonal($personal),
                'LASTNAME' => $this->lastNameFromPersonal($personal),
                ...$this->companyAttributesFromPersonal($personal),
            ])
            ->setListIds($listData['listIds'])
            ->setUnlinkListIds($listData['unlinkListIds']);
    }

    private function brevoListContexts(Personal $personal): array
    {
        $listContext = [
            'listIds' => [],
            'unlinkListIds' => [],
        ];

        $index = $personal->canAdvertiseByEmail()
            ? 'listIds'
            : 'unlinkListIds';

        $listContext[$index][] = $this->subscriberListId;

        return $listContext;
    }

    /**
     * @return string[]
     */
    private function driversLicenceLabels(): array
    {
        return $this->driversLicenceLabels ??= array_values(array_unique(array_map(
            static fn (DriversLicence $driversLicence) => mb_strtoupper($driversLicence->label),
            $this->driversLicenceRepository->findAll(),
        )));
    }

    /**
     * @return string[]
     */
    private function dealerLabels(): array
    {
        return $this->dealerLabels ??= array_values(array_unique(array_filter(array_map(
            self::dealerLabel(...),
            $this->dealerRepository->supplierNames(),
        ))));
    }

    private static function dealerLabel(string $supplierName): ?string
    {
        return mb_strtoupper(trim($supplierName)) ?: null;
    }

    /**
     * @return string[]
     */
    private function driversLicencesFromPersonal(Personal $personal): array
    {
        $labels = [];
        foreach ($personal->companies as $employee) {
            $company = $employee->company;
            if ($company->isDisabled() || !$company->drivingSchool) {
                continue;
            }

            foreach ($company->drivingSchool->driversLicences as $driversLicence) {
                $labels[] = mb_strtoupper($driversLicence->label);
            }
        }

        $labels = array_values(array_unique($labels));
        sort($labels);

        return $labels;
    }

    /**
     * @return string[]
     */
    private function dealersFromPersonal(Personal $personal): array
    {
        $labels = [];
        foreach ($personal->companies as $employee) {
            $company = $employee->company;
            if ($company->isDisabled()) {
                continue;
            }

            foreach ($company->dealers as $dealer) {
                $label = self::dealerLabel($dealer->supplier->name);
                if (null !== $label) {
                    $labels[] = $label;
                }
            }
        }

        $labels = array_values(array_unique($labels));
        sort($labels);

        return $labels;
    }

    /**
     * @return array<string, string[]>
     */
    private function companyAttributesFromPersonal(Personal $personal): array
    {
        return [
            self::DRIVERS_LICENCES_ATTRIBUTE => $this->driversLicencesFromPersonal($personal),
            self::DEALERS_ATTRIBUTE => $this->dealersFromPersonal($personal),
        ];
    }

    private function firstNameFromPersonal(Personal $personal): ?string
    {
        return $personal->initials;
    }

    private function lastNameFromPersonal(Personal $personal): ?string
    {
        return trim($personal->surnameAffix.' '.$personal->surname);
    }
}
