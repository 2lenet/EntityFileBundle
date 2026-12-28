<?php

namespace Lle\EntityFileBundle\Tests\DependencyInjection;

use Lle\EntityFileBundle\Crudit\Brick\EntityFileBrickFactory;
use Lle\EntityFileBundle\DependencyInjection\Configuration;
use Lle\EntityFileBundle\DependencyInjection\LleEntityFileExtension;
use Lle\EntityFileBundle\EventListener\DeleteFilesWithEntityListener;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

class LleEntityFileExtensionTest extends TestCase
{
    /**
     * The files of the default storage are only for the account of the application: no access for the others
     * (S2). Octal on purpose, 0640 and 0750 are the integers 416 and 488.
     */
    public function testDefaultStorageDoesNotGiveAnyAccessToOtherAccounts(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter("kernel.project_dir", "/project");

        (new LleEntityFileExtension())->prepend($container);

        $flysystem = $container->getExtensionConfig("flysystem");
        self::assertCount(1, $flysystem);

        $storage = $flysystem[0]["storages"][Configuration::DEFAULT_STORAGE_ADAPTER];
        self::assertSame("local", $storage["adapter"]);
        self::assertSame("/project/data", $storage["options"]["directory"]);
        self::assertSame(
            [
                "file" => ["public" => 0640, "private" => 0640],
                "dir" => ["public" => 0750, "private" => 0750],
            ],
            $storage["options"]["permissions"],
        );
    }

    public function testBrickIsRegisteredWhenCruditIsInstalled(): void
    {
        $container = $this->load(["FrameworkBundle" => "x", "LleCruditBundle" => "x"]);

        self::assertTrue($container->hasDefinition(EntityFileBrickFactory::class));
        self::assertArrayHasKey("crudit.brick", $container->getDefinition(EntityFileBrickFactory::class)->getTags());
    }

    public function testBrickIsNotRegisteredWithoutCrudit(): void
    {
        $container = $this->load(["FrameworkBundle" => "x"]);

        self::assertFalse($container->hasDefinition(EntityFileBrickFactory::class));
        self::assertTrue($container->hasDefinition(EntityFileLoader::class));
    }

    /**
     * The constructor wants an EntityFileLoader: a closure or any other wrapper would be a TypeError
     * at the first flush of the application.
     */
    public function testListenerIsGivenTheLoaderItsConstructorExpects(): void
    {
        $definition = $this->load(["FrameworkBundle" => "x"])->getDefinition(DeleteFilesWithEntityListener::class);

        $arguments = $definition->getArguments();
        self::assertInstanceOf(Reference::class, $arguments[1]);
        self::assertSame(EntityFileLoader::class, (string)$arguments[1]);

        $parameter = (new \ReflectionMethod(DeleteFilesWithEntityListener::class, "__construct"))->getParameters()[1];
        self::assertSame(EntityFileLoader::class, (string)$parameter->getType());
    }

    public function testListenerIsRegisteredOnTheEventsItHandles(): void
    {
        $definition = $this->load(["FrameworkBundle" => "x"])->getDefinition(DeleteFilesWithEntityListener::class);

        $events = array_column($definition->getTag("doctrine.event_listener"), "event");
        self::assertEqualsCanonicalizing(["onFlush", "postFlush", "onClear"], $events);
    }

    /**
     * @param array<string, string> $bundles
     */
    private function load(array $bundles): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter("kernel.project_dir", "/project");
        $container->setParameter("kernel.bundles", $bundles);

        (new LleEntityFileExtension())->load([], $container);

        return $container;
    }
}
