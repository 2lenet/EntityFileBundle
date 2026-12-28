<?php

namespace Lle\EntityFileBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Gedmo\SoftDeleteable\SoftDeleteableListener;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Removes the files of an entity that is removed (see the "delete_with_entity" option): the rows with it,
 * in the same flush, and the stored contents once the flush went through.
 *
 * Everything is decided in onFlush, from what the flush is really going to delete: an entity that was removed and
 * then persisted again or detached ($em->clear()) keeps its files. The stored contents of any EntityFile whose
 * removal is flushed go too, even when the application removed it directly.
 *
 * Only for what goes through the ORM: a DQL or SQL DELETE triggers nothing, and neither does a database cascade.
 */
class DeleteFilesWithEntityListener
{
    /**
     * The files whose removal the current flush of each entity manager is going to commit.
     * Weak: nothing is kept for an entity manager that is gone (a failed flush closes it).
     *
     * @var \WeakMap<EntityManagerInterface, list<EntityFileInterface>>
     */
    private \WeakMap $removed;

    public function __construct(
        private ParameterBagInterface $parameters,
        private EntityFileLoader $loader,
    )
    {
        $this->removed = new \WeakMap();
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        // Whatever a previous flush that failed left is not going to be committed
        unset($this->removed[$em]);

        /** @var array<string, array<string, mixed>> $configurations */
        $configurations = $this->parameters->get("lle.entity_file.configurations");

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof EntityFileInterface) {
                continue;
            }

            $entityId = method_exists($entity, "getId") ? $entity->getId() : null;
            if ($entityId === null) {
                continue;
            }

            foreach ($configurations as $configName => $config) {
                /** @var class-string $class */
                $class = $config["class"];

                if (!($config["delete_with_entity"] ?? true) || !$entity instanceof $class) {
                    continue;
                }

                if ($this->isSoftDeleted($em, $entity)) {
                    continue;
                }

                /** @var class-string $entityFileClass */
                $entityFileClass = $config["entity_file_class"];

                /** @var EntityFileInterface[] $files */
                $files = $em->getRepository($entityFileClass)->findBy([
                    "configName" => $configName,
                    "entityId" => $entityId,
                ]);

                foreach ($files as $file) {
                    $em->remove($file);
                }
            }
        }

        $removed = [];
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof EntityFileInterface) {
                $removed[] = $entity;
            }
        }

        if ($removed !== []) {
            $this->removed[$em] = $removed;
        }
    }

    /**
     * The contents only go once the rows are gone: a failed flush must not leave rows without their files.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $removed = $this->removed[$em] ?? [];
        unset($this->removed[$em]);

        /** @var array<string, array<string, mixed>> $configurations */
        $configurations = $this->parameters->get("lle.entity_file.configurations");

        foreach ($removed as $file) {
            $configName = $file->getConfigName();

            if ($configName === null || !isset($configurations[$configName])) {
                continue;
            }

            $this->loader->get($configName)->discard($file);
        }
    }

    public function onClear(OnClearEventArgs $args): void
    {
        unset($this->removed[$args->getObjectManager()]);
    }

    /**
     * A Gedmo SoftDeleteable entity is not deleted by remove(): it is only marked, and can be restored. Its files stay.
     * Gedmo is asked, not the mapping: it knows every format (attributes, annotations, XML, YAML) and the inheritance.
     * Like Gedmo, a remove() of an entity that is already marked (and "hardDelete" on) is a real deletion.
     */
    private function isSoftDeleted(EntityManagerInterface $em, object $entity): bool
    {
        foreach ($em->getEventManager()->getListeners(Events::onFlush) as $listener) {
            if (!$listener instanceof SoftDeleteableListener) {
                continue;
            }

            $metadata = $em->getClassMetadata($entity::class);
            $config = $listener->getConfiguration($em, $metadata->getName());

            if (empty($config["softDeleteable"])) {
                continue;
            }

            $deletedAt = $metadata->getFieldValue($entity, $config["fieldName"]);
            $reallyDeleted = !empty($config["hardDelete"])
                && $deletedAt instanceof \DateTimeInterface
                && $deletedAt <= new \DateTimeImmutable();

            return !$reallyDeleted;
        }

        return false;
    }
}
