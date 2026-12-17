<?php

namespace Lle\EntityFileBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Loader;

class LleEntityFileExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new Loader\YamlFileLoader($container, new FileLocator(__DIR__ . "/../Resources/config"));
        $loader->load("services.yaml");

        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->setParameter("lle.entity_file.configurations", $config["configurations"]);

        // the brick: only when Crudit is installed (optional dependency)
        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter("kernel.bundles");
        if (isset($bundles["LleCruditBundle"])) {
            $loader->load("services_crudit.yaml");
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        /** @var string $projectDir */
        $projectDir = $container->getParameter("kernel.project_dir");

        $container->prependExtensionConfig("flysystem", [
            "storages" => [
                Configuration::DEFAULT_STORAGE_ADAPTER => [
                    "adapter" => "local",
                    "options" => [
                        "directory" => $projectDir . "/data",
                        // Octal: the owner reads and writes, its group reads, the others have no access
                        "permissions" => [
                            "file" => [
                                "public" => 0640,
                                "private" => 0640,
                            ],
                            "dir" => [
                                "public" => 0750,
                                "private" => 0750,
                            ]
                        ]
                    ],
                ],
            ],
        ]);
    }
}
