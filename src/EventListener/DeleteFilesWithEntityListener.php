<?php

namespace Lle\EntityFileBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Removes the files of an entity that is removed (see the "delete_with_entity" option): the rows with it,
 * in the same flush, and the stored contents once the flush went through.
 *
 * Only for what goes through the ORM: a DQL or SQL DELETE triggers nothing, and neither does a database cascade.
 */
class DeleteFilesWithEntityListener
{
    /** @var array<int, array{EntityManagerInterface, string, EntityFileInterface}> */
    private array $removed = [];

    public function __construct(
        private ParameterBagInterface $parameters,
        private ServiceLocator $storageLocator,
    )
    {
    }

    public function preRemove(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();
        $em = $args->getObjectManager();

        if ($entity instanceof EntityFileInterface || !$em instanceof EntityManagerInterface) {
            return;
        }

        $entityId = method_exists($entity, "getId") ? $entity->getId() : null;
        if ($entityId === null) {
            return;
        }

        /** @var array<string, array<string, mixed>> $configurations */
        $configurations = $this->parameters->get("lle.entity_file.configurations");

        foreach ($configurations as $configName => $config) {
            /** @var class-string $class */
            $class = $config["class"];

            if (!($config["delete_with_entity"] ?? true) || !$entity instanceof $class) {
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
                $this->removed[] = [$em, $configName, $file];
            }
        }
    }

    /**
     * The contents only go once the rows are gone: a failed flush must not leave rows without their files.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $removed = $this->removed;
        $this->removed = [];

        foreach ($removed as $entry) {
            [$em, $configName, $file] = $entry;

            // another entity manager flushes later
            if ($em !== $args->getObjectManager()) {
                $this->removed[] = $entry;
                continue;
            }

            (new EntityFileManager($this->parameters, $this->storageLocator, $em, $configName))->discard($file);
        }
    }
}
