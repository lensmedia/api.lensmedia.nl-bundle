<?php

declare(strict_types=1);

namespace Lens\Bundle\LensApiBundle\Doctrine\Event;

use Brevo\Client\ApiException;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\ObjectManager;
use GuzzleHttp\Exception\GuzzleException;
use Lens\Bundle\LensApiBundle\Brevo\Brevo;
use Lens\Bundle\LensApiBundle\Entity\Company\Company;
use Lens\Bundle\LensApiBundle\Entity\Company\DrivingSchool\DrivingSchool;
use Lens\Bundle\LensApiBundle\Entity\Company\Employee;
use Lens\Bundle\LensApiBundle\Entity\ContactMethod;
use Lens\Bundle\LensApiBundle\Entity\Personal\Personal;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Synchronize personal with Brevo when doctrine updates entities/collections.
 *
 * Works when:
 * Personal object is added, updated or deleted
 * Personal email contact method is added, updated or deleted
 * Email advertise option is added or removed
 * Personal starts or stops working at a company
 * Company where personal works at is updated, or starts or stops becoming a dealer
 * Driving school where personal works at is updated, or gains or loses a drivers licence
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'lens_api')]
class UpdateBrevoListener
{
    private array $isHandled = [];
    private static ObjectManager $manager;

    private const string CREATE = 'create';
    private const string UPDATE = 'update';
    private const string DELETE = 'delete';

    public function __construct(
        private readonly ?Brevo $brevo,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'kernel.debug')]
        private bool $isDebug = false,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if (!$this->brevo || $this->isDebug) {
            return;
        }

        self::$manager = $event->getObjectManager();

        $this->listRequiredBrevoSynchronizationChanges();
        $this->synchronizeHandledChangesWithBrevo();
        $this->isHandled = [];
    }

    private function listRequiredBrevoSynchronizationChanges(): void
    {
        $uow = self::$manager->getUnitOfWork();

        // These 3 take care of Personal/ContactMethod add/update/deletion.
        $this->handleEntityInsertions($uow->getScheduledEntityInsertions());
        $this->handleEntityUpdates($uow->getScheduledEntityUpdates());
        $this->handleEntityDeletions($uow->getScheduledEntityDeletions());

        // Handle add/remove email option, or company becoming a dealer or not.
        $this->handleCollectionUpdates($uow->getScheduledCollectionUpdates());
        $this->handleCollectionDeletions($uow->getScheduledCollectionDeletions());
    }

    private function handleEntityInsertions(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->handleEntity($entity, self::CREATE);
        }
    }

    private function handleEntityUpdates(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->handleEntity($entity, self::UPDATE);
        }
    }

    private function handleEntityDeletions(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->handleEntity($entity, self::DELETE);
        }
    }

    private function handleEntity(object $entity, string $operation): void
    {
        if ($entity instanceof Personal) {
            $this->markAsHandled($entity, $operation);
        } elseif ($entity instanceof ContactMethod) {
            if ($entity->isEmail() && $entity->personal) {
                $this->markAsHandled($entity->personal, $operation);
            }
        } elseif ($entity instanceof Company) {
            $this->markEmployeesAsHandled($entity);
        } elseif ($entity instanceof DrivingSchool) {
            $this->markEmployeesAsHandled($entity->company);
        } elseif ($entity instanceof Employee) {
            $this->markAsHandled($entity->personal, self::UPDATE);
        }
    }

    private function handleCollectionUpdates(array $collections): void
    {
        foreach ($collections as $collection) {
            $this->handleCollection($collection);
        }
    }

    private function handleCollectionDeletions(array $collections): void
    {
        foreach ($collections as $collection) {
            $this->handleCollection($collection);
        }
    }

    private function handleCollection(PersistentCollection $collection): void
    {
        $owner = $collection->getOwner();
        if ($owner instanceof Personal) {
            $this->markAsHandled($owner, self::UPDATE);
        } elseif ($owner instanceof Company) {
            $this->markEmployeesAsHandled($owner);
        } elseif ($owner instanceof DrivingSchool) {
            $this->markEmployeesAsHandled($owner->company);
        }
    }

    private function markEmployeesAsHandled(Company $company): void
    {
        foreach ($company->employees as $employee) {
            $this->markAsHandled($employee->personal, self::UPDATE);
        }
    }

    private function markAsHandled(Personal $personal, string $operation): void
    {
        if (($this->isHandled[(string)$personal->id]['operation'] ?? null) === self::DELETE) {
            return;
        }

        $this->isHandled[(string)$personal->id] = [
            'personal' => $personal,
            'operation' => $operation,
        ];
    }

    private function synchronizeHandledChangesWithBrevo(): void
    {
        // After inspection, all operations are 'updates' since we compare personal object,
        // leaving these as is though in case doctrine decides to be different suddenly
        foreach ($this->isHandled as ['personal' => $personal, 'operation' => $operation]) {
            switch ($operation) {
                case self::CREATE:
                    $this->synchronizeCreate($personal);
                    break;

                case self::UPDATE:
                    $this->synchronizeUpdate($personal);
                    break;

                case self::DELETE:
                    $this->synchronizeDelete($personal);
                    break;
            }
        }
    }

    private function synchronizeCreate(Personal $personal): void
    {
        try {
            $this->brevo->createContact($personal);
        } catch (ApiException|GuzzleException $exception) {
            $this->handleException($exception);
        }
    }

    private function synchronizeUpdate(Personal $personal): void
    {
        $uow = self::$manager->getUnitOfWork();

        // Update requires old email to be passed to method.
        $oldEmail = null;
        if (null !== $personal->emailContactMethod()) {
            $changes = $uow->getEntityChangeSet($personal->emailContactMethod());
            if (!empty($changes)) {
                $oldEmail = $changes['value'][0];
            }
        }

        try {
            if ($personal->emailAdvertisement()) {
                $this->brevo->updateContact($personal, $oldEmail);
            } else {
                $this->brevo->deleteContact($oldEmail ?? $personal);
            }
        } catch (ApiException|GuzzleException $exception) {
            $this->handleException($exception);
        }
    }

    private function synchronizeDelete(Personal $personal): void
    {
        try {
            $this->brevo->deleteContact($personal);
        } catch (ApiException|GuzzleException $exception) {
            $this->handleException($exception);
        }
    }

    private function handleException(Throwable $exception): void
    {
        $this->logger->error(__CLASS__.' returned an error: '.$exception->getMessage(), [
            'exception' => $exception,
        ]);
    }
}
