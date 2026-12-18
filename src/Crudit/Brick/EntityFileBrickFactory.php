<?php

namespace Lle\EntityFileBundle\Crudit\Brick;

use Lle\CruditBundle\Brick\AbstractBasicBrickFactory;
use Lle\CruditBundle\Contracts\BrickConfigInterface;
use Lle\CruditBundle\Dto\BrickView;
use Lle\CruditBundle\Resolver\ResourceResolver;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class EntityFileBrickFactory extends AbstractBasicBrickFactory
{
    public function __construct(
        ResourceResolver $resourceResolver,
        RequestStack $requestStack,
        private EntityFileLoader $loader,
        private UrlGeneratorInterface $urlGenerator,
        private Security $security,
    )
    {
        parent::__construct($resourceResolver, $requestStack);
    }

    public function support(BrickConfigInterface $brickConfigurator): bool
    {
        return (EntityFileBrickConfig::class === get_class($brickConfigurator));
    }

    public function buildView(BrickConfigInterface $brickConfigurator): BrickView
    {
        /** @var EntityFileBrickConfig $brickConfigurator */

        $resource = $brickConfigurator->getDataSource()->get($this->getRequest()->attributes->get("id"));
        $files = $this->getFiles($brickConfigurator->getConfigName(), $resource);
        $manager = $this->loader->get($brickConfigurator->getConfigName());
        $extensions = $manager->getAllowedExtensions();
        $config = $manager->getConfig();

        $view = new BrickView($brickConfigurator);
        $view
            ->setTemplate("@LleEntityFile/crudit/brick/entity_file")
            ->setData([
                "files" => $files,
                "resource" => $resource,
                // The server refuses anyway, the dropzone must not promise what it will refuse
                "canWrite" => $this->security->isGranted($config["role_write"], $resource),
                "canDelete" => $this->security->isGranted($config["role_delete"], $resource),
                // Dropzone format, empty without "included_mime_types": Dropzone cannot exclude, the server checks
                "maxFilesize" => $this->getMaxFilesize($manager),
                "acceptedFiles" => implode(",", array_map(fn (string $extension) => "." . $extension, $extensions)),
            ])
            ->setConfig($brickConfigurator->getConfig($this->getRequest()));

        return $view;
    }

    /**
     * The size announced by the dropzone, in MiB: the smallest of "max_size" and of the limits of PHP,
     * rounded down. Null when nothing limits it. Only a convenience: the server checks.
     */
    private function getMaxFilesize(EntityFileManager $manager): ?float
    {
        $limit = min($manager->getMaxSize() ?? PHP_INT_MAX, UploadedFile::getMaxFilesize());

        return $limit >= PHP_INT_MAX ? null : floor($limit / 1048576 * 100) / 100;
    }

    protected function getFiles(string $configName, object $resource): array
    {
        $manager = $this->loader->get($configName);
        $config = $manager->getConfig();

        // The files are listed with the entity they are attached to, as the controller reads them
        if (!$this->security->isGranted($config["role"], $resource)) {
            return [];
        }

        $files = $manager->get($resource);

        $result = [];

        /** @var EntityFileInterface $file */
        foreach ($files as $file) {
            if (!$this->security->isGranted($config["role"], $file)) {
                continue;
            }

            $url = $this->urlGenerator->generate("lle_entityfile_entityfile_readbypath", [
                "configName" => $configName,
                "path" => $file->getPath(),
            ]);
            $deleteUrl = $this->urlGenerator->generate("lle_entityfile_entityfile_deletebypath", [
                "configName" => $configName,
                "path" => $file->getPath(),
            ]);
            $isImage = str_starts_with($file->getMimeType(), "image/");

            $result[] = [
                "url" => $url,
                "deleteUrl" => $deleteUrl,
                "name" => $file->getName(),
                "path" => $file->getPath(),
                "size" => $file->getSize(),
                "resizeThumbnail" => $isImage,
                "disablePreview" => !$isImage,
            ];
        }

        return $result;
    }
}
