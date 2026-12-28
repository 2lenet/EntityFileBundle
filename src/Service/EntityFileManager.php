<?php

namespace Lle\EntityFileBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Lle\EntityFileBundle\DependencyInjection\Configuration;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Exception\EntityFileException;
use Lle\EntityFileBundle\Exception\FileTypeNotAllowedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;

class EntityFileManager
{
    /** Types finfo returns when it cannot tell, the same list as league/mime-type-detection */
    private const INCONCLUSIVE_MIME_TYPES = [
        "application/x-empty",
        "text/plain",
        "text/x-asm",
        "application/octet-stream",
        "inode/x-empty",
    ];

    /** C0 and C1 controls, DEL, and the characters that change the direction of the text (RLO...) */
    private const FORBIDDEN_NAME_CHARACTERS = '/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** Size of the "path" column of the EntityFile, and of a file name on most file systems */
    public const MAX_PATH_LENGTH = 255;

    /** Length of the random prefix and of the underscore, see generatePathPrefix() */
    private const PATH_PREFIX_LENGTH = 33;

    private FilesystemOperator $storage;

    /** @var array<string, mixed> */
    private array $config;

    public function __construct(
        private ParameterBagInterface  $parameters,
        ServiceLocator                 $storageLocator,
        private EntityManagerInterface $em,
        private string                 $configName,
        private ?LoggerInterface       $logger = null,
    )
    {
        /** @var array<string, array<string, mixed|class-string>> $configurations */
        $configurations = $this->parameters->get("lle.entity_file.configurations");

        if (!isset($configurations[$configName])) {
            throw new EntityFileException("Configuration '$configName' does not exist.");
        }

        $this->config = $configurations[$this->configName];
        $this->storage = $storageLocator->get($this->config["storage_adapter"]);
    }

    /**
     * Retrieve all EntityFiles for one entity.
     *
     * @param object $entity the entity to search for
     * @return EntityFileInterface[]
     */
    public function get(object $entity): array
    {
        /** @var class-string $entityClass */
        $entityClass = $this->config["entity_file_class"];

        /** @var EntityFileInterface[] $result */
        $result = $this->em->getRepository($entityClass)
            ->findBy([
                "configName" => $this->configName,
                "entityId" => method_exists($entity, 'getId') ? $entity->getId() : null,
            ]);

        return $result;
    }

    /**
     * Retrieve one EntityFile for one entity.
     * Use only when you are sure there is only one file per entity.
     *
     * @param object $entity the entity to search for
     * @return EntityFileInterface|null
     */
    public function getOne(object $entity): ?EntityFileInterface
    {
        /** @var class-string $entityClass */
        $entityClass = $this->config["entity_file_class"];

        /** @var EntityFileInterface|null $result */
        $result = $this->em->getRepository($entityClass)
            ->findOneBy([
                "configName" => $this->configName,
                "entityId" => method_exists($entity, 'getId') ? $entity->getId() : null,
            ]);

        return $result;
    }

    /**
     * @param EntityFileInterface $entityFile the EntityFile to read
     * @return string
     */
    public function read(EntityFileInterface $entityFile): string
    {
        return $this->storage->read($this->configName . "/" . $entityFile->getPath());
    }

    /**
     * @param EntityFileInterface $entityFile the EntityFile to read
     * @return resource
     */
    public function readStream(EntityFileInterface $entityFile)
    {
        return $this->storage->readStream($this->configName . "/" . $entityFile->getPath());
    }

    /**
     * Create and write an EntityFile
     *
     * @param object $entity entity to link to the file
     * @param resource|File|string $data file contents, an UploadedFile is checked by isAllowed()
     * @param string $name name of the file
     * @return EntityFileInterface the new EntityFile
     * @throws FileTypeNotAllowedException if an UploadedFile is refused by the type options
     */
    public function save(object $entity, $data, string $name): EntityFileInterface
    {
        // What a client sends is checked here too, not only by the upload route: an import or a command
        // that passes it on does not bypass the type check
        if ($data instanceof UploadedFile && !$this->isAllowed($data)) {
            throw new FileTypeNotAllowedException(sprintf(
                "The type of the file \"%s\" is not accepted by the configuration \"%s\".",
                $data->getClientOriginalName(),
                $this->configName,
            ));
        }

        $entityFile = $this->create($entity, $name);
        $this->write($entityFile, $data);

        return $entityFile;
    }

    /**
     * Delete an EntityFile
     *
     * @param EntityFileInterface $entityFile the entity file to delete
     * @return void
     */
    public function delete(EntityFileInterface $entityFile): void
    {
        // The row first: if the database refuses, the file is still there for the row that stays.
        // The other way round, a row would point to a file that no longer exists.
        // The stored contents go with the flush: DeleteFilesWithEntityListener removes them once it went through.
        $this->em->remove($entityFile);
        $this->em->flush();
    }

    /**
     * Move an EntityFile. Always use this method if you want to rename a file.
     *
     * @param EntityFileInterface $entityFile the EntityFile to move
     * @param string $path the new path
     * @return void
     */
    public function move(EntityFileInterface $entityFile, string $path): void
    {
        $this->storage->move(
            $this->configName . "/" . $entityFile->getPath(),
            $this->configName . "/" . $path
        );

        $entityFile->setPath($path);
    }

    /**
     * Create an EntityFile
     *
     * @param object $entity entity to link to the file
     * @param string $name name of the file
     * @return EntityFileInterface the new EntityFile
     */
    public function create(object $entity, string $name): EntityFileInterface
    {
        $entityId = method_exists($entity, 'getId') ? $entity->getId() : null;

        // entityId is an integer column: no UUID or text identifier, and the entity must be flushed first
        if (!is_int($entityId) && !(is_string($entityId) && ctype_digit($entityId))) {
            throw new EntityFileException(sprintf(
                "The entity \"%s\" has no integer identifier (persist and flush it before attaching a file).",
                $entity::class,
            ));
        }

        /** @var EntityFileInterface $entityFile */
        $entityFile = new $this->config["entity_file_class"]();

        $entityFile
            ->setEntityId((int)$entityId)
            ->setConfigName($this->configName)
            ->setName($name)
            ->setPath(self::generatePathPrefix() . "_" . $name);

        return $entityFile;
    }

    /**
     * Random, so that two files of the same name never share a path, whatever the entity and the time.
     */
    private static function generatePathPrefix(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Write an EntityFile
     *
     * @param EntityFileInterface $entityFile the EntityFile
     * @param resource|File|string $data file contents
     * @return void
     */
    public function write(EntityFileInterface $entityFile, $data): void
    {
        $path = $this->configName . "/" . $entityFile->getPath();

        switch (true) {
            case is_resource($data):
                $this->storage->writeStream($path, $data);
                break;
            case $data instanceof File:
                // A stream, not getContent(): the whole file would be loaded in the memory of PHP
                $stream = fopen($data->getPathname(), "rb");
                if ($stream === false) {
                    throw new EntityFileException(sprintf("Cannot read the file \"%s\".", $data->getPathname()));
                }

                try {
                    $this->storage->writeStream($path, $stream);
                } finally {
                    fclose($stream);
                }
                break;
            case is_string($data):
            default:
                $this->storage->write($path, (string)$data);
                break;
        }

        // Same detection as isAllowed(), so that the stored type is the one that was checked
        $mimeType = ($data instanceof File ? $this->guessMimeType($data) : null) ?? $this->storage->mimeType($path);
        $size = $this->storage->fileSize($path);

        $entityFile->setMimeType($mimeType);
        $entityFile->setSize($size);
    }

    /**
     * Remove the stored contents of an EntityFile that has no row in the database (the flush failed, or the row is gone).
     * Never throws, a failure is logged as a warning: it runs while another error is being handled.
     */
    public function discard(EntityFileInterface $entityFile): void
    {
        try {
            $this->storage->delete($this->configName . "/" . $entityFile->getPath());
        } catch (\Throwable $exception) {
            // Nothing more can be done, and the original error matters more: but the content stays orphaned
            $this->logger?->warning("The stored file of an EntityFile could not be removed.", [
                "configName" => $this->configName,
                "path" => $entityFile->getPath(),
                "exception" => $exception,
            ]);
        }
    }

    /**
     * @return int the longest name that gives a path that fits in the "path" column, with its random prefix
     */
    public function getMaxNameLength(): int
    {
        return self::MAX_PATH_LENGTH - self::PATH_PREFIX_LENGTH;
    }

    /**
     * @return int|null the "max_size" option, in bytes
     */
    public function getMaxSize(): ?int
    {
        /** @var int|null */
        return $this->config["max_size"] ?? null;
    }

    /**
     * @return bool true if the "max_files" option is set and this entity already has that many files
     */
    public function hasReachedMaxFiles(object $entity): bool
    {
        $maxFiles = $this->config["max_files"] ?? null;

        if ($maxFiles === null) {
            return false;
        }

        /** @var class-string $entityClass */
        $entityClass = $this->config["entity_file_class"];

        return $this->em->getRepository($entityClass)->count([
            "configName" => $this->configName,
            "entityId" => method_exists($entity, "getId") ? $entity->getId() : null,
        ]) >= (int)$maxFiles;
    }

    /**
     * Check a file against the "included_mime_types" or "excluded_mime_types" option.
     *
     * With "included_mime_types": its type (see guessMimeType()) must be included, and its extension
     * must belong to one of the included types, not necessarily to its own type.
     * Refuses both "photo.jpg" holding HTML and a JPEG named "photo.html".
     *
     * With "excluded_mime_types": its type must not be excluded, and its extension must not belong
     * to an excluded type nor to Configuration::DEFAULT_EXCLUDED_EXTENSIONS. Refuses "photo.jpg" holding PHP,
     * a JPEG named "photo.php" and a GIF holding PHP named "photo.phtml".
     *
     * @param File $file the file to check
     * @return bool
     */
    public function isAllowed(File $file): bool
    {
        // Control and bidirectional characters hide the real extension of a name once displayed
        // (an invalid UTF-8 name makes preg_match() return false: refused too)
        if (
            $file instanceof UploadedFile
            && preg_match(self::FORBIDDEN_NAME_CHARACTERS, $file->getClientOriginalName()) !== 0
        ) {
            return false;
        }

        if ($this->getIncludedMimeTypes() === [] && $this->getExcludedMimeTypes() === []) {
            return true;
        }

        $mimeType = $this->guessMimeType($file);

        if ($mimeType === null || !$this->isAllowedMimeType($mimeType)) {
            return false;
        }

        $extension = $this->getExtension($file);

        return $this->getIncludedMimeTypes() !== []
            ? in_array($extension, $this->getAllowedExtensions(), true)
            : !in_array($extension, $this->getExcludedExtensions(), true);
    }

    /**
     * Detect the type from the contents. When the contents are inconclusive (plain text, binary...),
     * fall back to the extension: a CSV is "text/csv", not "text/plain".
     *
     * @param File $file the file to check
     * @return string|null null if the contents could not be read, the extension alone is not trusted
     */
    public function guessMimeType(File $file): ?string
    {
        $mimeType = $file->getMimeType();

        if ($mimeType !== null && in_array($mimeType, self::INCONCLUSIVE_MIME_TYPES, true)) {
            $mimeType = MimeTypes::getDefault()->getMimeTypes($this->getExtension($file))[0] ?? $mimeType;
        }

        return $mimeType;
    }

    /**
     * @param string $mimeType the MIME type to check
     * @return bool true if this type is included, or not excluded when no inclusion list is set
     */
    public function isAllowedMimeType(string $mimeType): bool
    {
        $mimeType = strtolower($mimeType);

        if ($this->getIncludedMimeTypes() !== []) {
            return in_array($mimeType, $this->getIncludedMimeTypes(), true);
        }

        return !in_array($mimeType, $this->getExcludedMimeTypes(), true);
    }

    /**
     * @return string[] the extensions of the included MIME types, empty if no inclusion list is set
     */
    public function getAllowedExtensions(): array
    {
        return $this->getExtensions($this->getIncludedMimeTypes());
    }

    /**
     * @return string[] the extensions of the excluded MIME types and Configuration::DEFAULT_EXCLUDED_EXTENSIONS,
     *                  empty if an inclusion list is set or the exclusion list is empty
     */
    public function getExcludedExtensions(): array
    {
        if ($this->getExcludedMimeTypes() === []) {
            return [];
        }

        return array_values(array_unique(array_merge(
            $this->getExtensions($this->getExcludedMimeTypes()),
            Configuration::DEFAULT_EXCLUDED_EXTENSIONS,
        )));
    }

    /**
     * @param string[] $mimeTypes
     * @return string[] lowercase
     */
    private function getExtensions(array $mimeTypes): array
    {
        $knownTypes = MimeTypes::getDefault();

        return array_values(array_unique(array_map("strtolower", array_merge(
            [],
            ...array_map(fn (string $type) => $knownTypes->getExtensions($type), $mimeTypes)
        ))));
    }

    /** @return string[] lowercase, see Configuration */
    private function getIncludedMimeTypes(): array
    {
        /** @var string[] */
        return $this->config["included_mime_types"] ?? [];
    }

    /** @return string[] lowercase, empty if an inclusion list is set, see Configuration */
    private function getExcludedMimeTypes(): array
    {
        /** @var string[] */
        return $this->config["excluded_mime_types"] ?? [];
    }

    /**
     * Trailing dots and spaces are dropped first: Windows ignores them, so "shell.php." is "shell.php" there,
     * and pathinfo() finds no extension, or "php ", in these names.
     */
    private function getExtension(File $file): string
    {
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename();

        return strtolower(pathinfo(rtrim($name, ". \t\n\r\0\x0B"), PATHINFO_EXTENSION));
    }

    protected function getStorage(string $configName): FilesystemOperator
    {
        return $this->storage;
    }

    public function getConfigName(): string
    {
        return $this->configName;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }
}
