<?php

namespace Lle\EntityFileBundle\Tests\DependencyInjection;

use Lle\EntityFileBundle\DependencyInjection\Configuration;
use Lle\EntityFileBundle\DependencyInjection\LleEntityFileExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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
}
