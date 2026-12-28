<?php

namespace Lle\EntityFileBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Lle\EntityFileBundle\DependencyInjection\Configuration;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\Exception\EntityFileException;
use Lle\EntityFileBundle\Exception\FileTypeNotAllowedException;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use Doctrine\ORM\Mapping\UniqueConstraint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class EntityFileManagerTest extends TestCase
{
    // 1x1 transparent PNG
    private const PNG = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";

    /** @var string[] */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        array_map("unlink", $this->tmpFiles);
        $this->tmpFiles = [];
    }

    /**
     * @param string[] $mimeTypes
     */
    #[DataProvider("provideIncludedFiles")]
    public function testIsAllowedWithIncludedMimeTypes(array $mimeTypes, string $contents, string $name, bool $expected): void
    {
        $manager = $this->createManager($mimeTypes);

        self::assertSame($expected, $manager->isAllowed($this->createUploadedFile($contents, $name)));
    }

    public static function provideIncludedFiles(): iterable
    {
        $png = (string)base64_decode(self::PNG);
        $html = "<html><body><script>alert(1)</script></body></html>";
        $csv = "a;b\n1;2\n";

        yield "no restriction" => [[], $html, "page.html", true];
        yield "accepted type and extension" => [["image/png"], $png, "logo.png", true];
        yield "uppercase extension" => [["image/png"], $png, "LOGO.PNG", true];
        yield "HTML named as an image" => [["image/png"], $html, "logo.png", false];
        yield "image named as HTML" => [["image/png"], $png, "logo.html", false];
        yield "no extension" => [["image/png"], $png, "logo", false];
        yield "refused type" => [["application/pdf"], $png, "logo.png", false];
        yield "extension of another accepted type" => [["image/png", "application/pdf"], $png, "logo.pdf", true];
        yield "CSV detected as text/plain, falls back to the extension" => [["text/csv"], $csv, "data.csv", true];
        yield "CSV is not text/plain" => [["text/plain"], $csv, "data.csv", false];
        yield "plain text" => [["text/plain"], "hello", "notes.txt", true];
    }

    #[DataProvider("provideExcludedFiles")]
    public function testIsAllowedWithDefaultExcludedMimeTypes(string $contents, string $name, bool $expected): void
    {
        $manager = $this->createManager([], Configuration::DEFAULT_EXCLUDED_MIME_TYPES);

        self::assertSame($expected, $manager->isAllowed($this->createUploadedFile($contents, $name)));
    }

    public static function provideExcludedFiles(): iterable
    {
        $png = (string)base64_decode(self::PNG);
        $php = "<?php system(\$_GET['c']);";

        yield "image" => [$png, "logo.png", true];
        yield "CSV" => ["a;b\n1;2\n", "data.csv", true];
        yield "plain text" => ["hello", "notes.txt", true];
        yield "no extension" => [$png, "logo", true];
        yield "PHP" => [$php, "shell.php", false];
        yield "PHP named as an image" => [$php, "logo.png", false];
        yield "PHP with an extension unknown to symfony/mime" => [$php, "shell.phtml", false];
        // finfo detects image/gif, only the extension refuses it
        yield "GIF/PHP polyglot named .phtml" => ["GIF89a<?php system(\$_GET['c']); ?>", "shell.phtml", false];
        yield "GIF/PHP polyglot named .phar" => ["GIF89a<?php system(\$_GET['c']); ?>", "shell.phar", false];
        yield "image named .htaccess" => [$png, ".htaccess", false];
        yield "image named as JSP" => [$png, "logo.jsp", false];
        yield "XML" => ['<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></html>', "page.xml", false];
        yield "image named as PHP" => [$png, "logo.php", false];
        yield "uppercase extension" => [$png, "LOGO.PHP", false];
        yield "SQL detected as text/plain, falls back to the extension" => ["DROP TABLE users;\n", "dump.sql", false];
        yield "shell script" => ["#!/bin/sh\nrm -rf /\n", "run.sh", false];
        yield "shell script without extension" => ["#!/bin/sh\nrm -rf /\n", "run", false];
        yield "HTML" => ["<html><body><script>alert(1)</script></body></html>", "page.html", false];
        yield "Word document with macros" => ["not really a document", "report.docm", false];
        yield "Excel document with macros" => ["not really a document", "report.xlsm", false];
        yield "PowerShell script" => ["Get-ChildItem", "run.ps1", false];
        yield "VBScript" => ["MsgBox 1", "run.vbs", false];
        yield "WAR archive" => [$png, "app.war", false];
        yield "Windows shortcut" => [$png, "link.lnk", false];
        yield "control character in the name" => [$png, "logo\x01.png", false];
        yield "NUL in the name" => [$png, "logo.php\0.png", false];
        yield "right-to-left override hides the extension" => [$png, "photo\u{202E}gpj.png", false];
        yield "invalid UTF-8 in the name" => [$png, "logo\xFF.png", false];
        yield "accents are fine" => [$png, "reçu été.png", true];
        // finfo detects image/gif: only the extension refuses it, and pathinfo() does not return "php" for these names
        yield "polyglot named with a trailing dot" => ["GIF89a<?php system(\$_GET['c']); ?>", "shell.php.", false];
        yield "polyglot named with a trailing space" => ["GIF89a<?php system(\$_GET['c']); ?>", "shell.php ", false];
        yield "SVG" => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', "logo.svg", false];
    }

    // S3: two files with the same name never share a path, even created within the same second

    public function testCreateGivesADifferentPathToEveryFileOfTheSameName(): void
    {
        $manager = $this->createManager([]);

        $paths = [];
        for ($i = 0; $i < 50; $i++) {
            $paths[] = $manager->create(new Report($i % 2 + 1), "scan.pdf")->getPath();
        }

        self::assertCount(50, array_unique($paths));
    }

    public function testCreatePathIsNotGuessableFromTheNameAndTheTime(): void
    {
        $path = (string)$this->createManager([])->create(new Report(1), "scan.pdf")->getPath();

        self::assertMatchesRegularExpression("/^[0-9a-f]{32}_scan\\.pdf$/", $path);
    }

    public function testEntityFileHasAUniqueIndexOnItsConfigurationAndPath(): void
    {
        $constraints = (new \ReflectionClass(EntityFile::class))->getAttributes(UniqueConstraint::class);

        self::assertCount(1, $constraints);
        self::assertSame(["config_name", "path"], $constraints[0]->newInstance()->columns);
    }

    #[DataProvider("provideEntitiesWithoutIntegerIdentifier")]
    public function testCreateRefusesAnEntityWithoutIntegerIdentifier(object $entity): void
    {
        $this->expectException(EntityFileException::class);

        $this->createManager([])->create($entity, "scan.pdf");
    }

    public static function provideEntitiesWithoutIntegerIdentifier(): iterable
    {
        yield "not flushed yet" => [new class () { public function getId(): ?int { return null; } }];
        yield "UUID" => [new class () { public function getId(): string { return "0b9d2f4e-3c7a-4c52-9f1e-6a8d3b7c1e20"; } }];
        yield "no identifier" => [new \stdClass()];
    }

    public function testCreateAcceptsAnIdentifierGivenAsDigits(): void
    {
        $entity = new class () { public function getId(): string { return "42"; } };

        self::assertSame(42, $this->createManager([])->create($entity, "scan.pdf")->getEntityId());
    }

    public function testDeleteRemovesTheRowAndLeavesTheContentsToTheListenerAfterTheFlush(): void
    {
        $calls = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method("remove")->willReturnCallback(function () use (&$calls): void {
            $calls[] = "remove";
        });
        $em->method("flush")->willReturnCallback(function () use (&$calls): void {
            $calls[] = "flush";
        });
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::never())->method("delete");

        $manager = $this->createManager([], [], $storage, $em);
        $manager->delete($manager->create(new Report(1), "scan.pdf"));

        self::assertSame(["remove", "flush"], $calls);
    }

    public function testDeleteKeepsTheContentsWhenTheDatabaseRefuses(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method("flush")->willThrowException(new \RuntimeException("database is down"));
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::never())->method("delete");

        $manager = $this->createManager([], [], $storage, $em);
        $entityFile = $manager->create(new Report(1), "scan.pdf");

        $this->expectException(\RuntimeException::class);

        $manager->delete($entityFile);
    }

    public function testCreateKeepsTheOriginalNameOfTheFile(): void
    {
        $entityFile = $this->createManager([])->create(new Report(1), "scan.pdf");

        self::assertSame("scan.pdf", $entityFile->getName());
    }

    // S4: a file is written as a stream, it is never loaded whole in memory

    public function testSaveWritesAFileAsAStream(): void
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::once())->method("writeStream")->willReturnCallback(
            function (string $path, $stream): void {
                self::assertIsResource($stream);
                self::assertSame("contents", stream_get_contents($stream));
            }
        );
        $storage->expects(self::never())->method("write");
        $storage->method("fileSize")->willReturn(8);
        $storage->method("mimeType")->willReturn("text/plain");

        $file = $this->createUploadedFile("contents", "scan.txt");
        $this->createManager([], [], $storage)->save(new Report(1), $file, "scan.txt");
    }

    // write(), move(): the three kinds of data and the stored type and size

    public function testWriteStoresAStringAndRecordsItsTypeAndSize(): void
    {
        [$storage, $directory] = $this->createLocalStorage();
        $manager = $this->createManager([], [], $storage);
        $entityFile = $manager->create(new Report(1), "notes.txt");

        $manager->write($entityFile, "hello");

        self::assertSame("hello", $storage->read("test/" . $entityFile->getPath()));
        self::assertSame("text/plain", $entityFile->getMimeType());
        self::assertSame(5, (int)$entityFile->getSize());
        $storage->deleteDirectory("test");
        rmdir($directory);
    }

    public function testWriteStoresAResource(): void
    {
        [$storage, $directory] = $this->createLocalStorage();
        $manager = $this->createManager([], [], $storage);
        $entityFile = $manager->create(new Report(1), "notes.txt");
        $stream = fopen("php://memory", "w+b");
        self::assertIsResource($stream);
        fwrite($stream, "from a stream");
        rewind($stream);

        $manager->write($entityFile, $stream);

        self::assertSame("from a stream", $storage->read("test/" . $entityFile->getPath()));
        self::assertSame(13, (int)$entityFile->getSize());
        $storage->deleteDirectory("test");
        rmdir($directory);
    }

    public function testWriteStoresAFileAndKeepsTheTypeOfItsContents(): void
    {
        [$storage, $directory] = $this->createLocalStorage();
        $manager = $this->createManager([], [], $storage);
        $entityFile = $manager->create(new Report(1), "logo.bin");

        $manager->write($entityFile, $this->createUploadedFile((string)base64_decode(self::PNG), "logo.bin"));

        self::assertSame("image/png", $entityFile->getMimeType());
        self::assertSame(strlen((string)base64_decode(self::PNG)), (int)$entityFile->getSize());
        $storage->deleteDirectory("test");
        rmdir($directory);
    }

    public function testMoveRenamesTheStoredFileAndUpdatesThePath(): void
    {
        [$storage, $directory] = $this->createLocalStorage();
        $manager = $this->createManager([], [], $storage);
        $entityFile = $manager->create(new Report(1), "notes.txt");
        $manager->write($entityFile, "hello");
        $oldPath = "test/" . $entityFile->getPath();

        $manager->move($entityFile, "archive/renamed.txt");

        self::assertSame("archive/renamed.txt", $entityFile->getPath());
        self::assertFalse($storage->fileExists($oldPath));
        self::assertSame("hello", $storage->read("test/archive/renamed.txt"));
        $storage->deleteDirectory("test");
        rmdir($directory);
    }

    public function testDiscardRemovesTheStoredFileAndNeverThrows(): void
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::once())->method("delete")
            ->with(self::stringStartsWith("test/"))
            ->willThrowException(new \RuntimeException("storage is down"));

        $manager = $this->createManager([], [], $storage);
        $manager->discard($manager->create(new Report(1), "scan.txt"));
    }

    public function testMaxNameLengthLeavesRoomForThePrefixInThePathColumn(): void
    {
        $manager = $this->createManager([]);
        $path = $manager->create(new Report(1), str_repeat("a", $manager->getMaxNameLength()))->getPath();

        self::assertSame(EntityFileManager::MAX_PATH_LENGTH, strlen((string)$path));
    }

    /**
     * The example of UPGRADE-1.4.md: an xlsm is detected as an xlsx from its contents, and its extension must belong to a listed type.
     */
    public function testIncludedMimeTypesCanAcceptAMacroWorkbookWithBothTypes(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped("ext-zip is needed to build a workbook.");
        }

        $path = tempnam(sys_get_temp_dir(), "xlsm");
        $zip = new \ZipArchive();
        $zip->open((string)$path, \ZipArchive::OVERWRITE);
        $zip->addFromString("[Content_Types].xml", '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString("xl/workbook.xml", '<?xml version="1.0"?><workbook/>');
        $zip->addFromString("xl/vbaProject.bin", "macros");
        $zip->close();
        $workbook = new UploadedFile((string)$path, "budget.xlsm", null, null, true);

        $xlsx = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
        $xlsm = "application/vnd.ms-excel.sheet.macroEnabled.12";

        try {
            // libmagic older than the detection of Office Open XML says application/zip: nothing to check then
            if ((new File((string)$path))->getMimeType() !== $xlsx) {
                self::markTestSkipped("This libmagic does not detect an Office Open XML workbook.");
            }

            self::assertTrue($this->createManager(["application/pdf", $xlsx, $xlsm])->isAllowed($workbook));
            // the extension xlsm belongs to none of these types
            self::assertFalse($this->createManager(["application/pdf", $xlsx])->isAllowed($workbook));
            // the detected type is not listed
            self::assertFalse($this->createManager(["application/pdf", $xlsm])->isAllowed($workbook));
        } finally {
            unlink((string)$path);
        }
    }

    public function testIncludedMimeTypesRefuseAnExtensionHiddenByTrailingDotsAndSpaces(): void
    {
        $manager = $this->createManager(["image/gif"]);
        $gif = "GIF89a<?php system(\$_GET['c']); ?>";

        self::assertTrue($manager->isAllowed($this->createUploadedFile($gif, "logo.gif")));
        // the extension is "gif" once the trailing dots and spaces are dropped
        self::assertTrue($manager->isAllowed($this->createUploadedFile($gif, "logo.gif. ")));
        self::assertFalse($manager->isAllowed($this->createUploadedFile($gif, "logo.php.")));
    }

    public function testControlCharactersAreRefusedWithoutAnyRestriction(): void
    {
        $manager = $this->createManager([], []);

        self::assertTrue($manager->isAllowed($this->createUploadedFile("hello", "notes.txt")));
        self::assertFalse($manager->isAllowed($this->createUploadedFile("hello", "notes\x07.txt")));
    }

    // S7: the type check is not only the one of the upload route

    public function testSaveRefusesAnUploadedFileOfARefusedType(): void
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::never())->method("writeStream");
        $storage->expects(self::never())->method("write");
        $manager = $this->createManager([], Configuration::DEFAULT_EXCLUDED_MIME_TYPES, $storage);
        $file = $this->createUploadedFile("GIF89a<?php system(\$_GET['c']); ?>", "shell.php.");

        $this->expectException(FileTypeNotAllowedException::class);

        $manager->save(new Report(1), $file, "shell.php.");
    }

    public function testSaveAcceptsAnUploadedFileOfAnAcceptedType(): void
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::once())->method("writeStream");
        $storage->method("fileSize")->willReturn(8);
        $storage->method("mimeType")->willReturn("text/plain");
        $manager = $this->createManager([], Configuration::DEFAULT_EXCLUDED_MIME_TYPES, $storage);

        $entityFile = $manager->save(new Report(1), $this->createUploadedFile("contents", "notes.txt"), "notes.txt");

        self::assertSame("notes.txt", $entityFile->getName());
    }

    public function testSaveDoesNotCheckAFileOfTheApplication(): void
    {
        // a generated file (export, import...) has a name chosen by the application, not by a client
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::once())->method("writeStream");
        $storage->method("fileSize")->willReturn(8);
        $storage->method("mimeType")->willReturn("text/plain");
        $manager = $this->createManager([], Configuration::DEFAULT_EXCLUDED_MIME_TYPES, $storage);

        $path = (string)tempnam(sys_get_temp_dir(), "entity_file_test");
        file_put_contents($path, "contents");
        $this->tmpFiles[] = $path;

        $manager->save(new Report(1), new File($path), "export");

        self::addToAssertionCount(1);
    }

    public function testEmptyExcludedMimeTypesAcceptEveryType(): void
    {
        $manager = $this->createManager([], []);

        self::assertTrue($manager->isAllowed($this->createUploadedFile("<?php echo 1;", "shell.php")));
    }

    public function testGuessMimeType(): void
    {
        $manager = $this->createManager([]);
        $png = (string)base64_decode(self::PNG);

        self::assertSame("text/csv", $manager->guessMimeType($this->createUploadedFile("a;b\n1;2\n", "data.csv")));
        self::assertSame("text/plain", $manager->guessMimeType($this->createUploadedFile("a;b\n1;2\n", "data")));
        // conclusive contents win over the extension
        self::assertSame("image/png", $manager->guessMimeType($this->createUploadedFile($png, "logo.txt")));
    }

    public function testIsAllowedMimeType(): void
    {
        self::assertTrue($this->createManager([])->isAllowedMimeType("text/html"));
        self::assertTrue($this->createManager(["image/png"])->isAllowedMimeType("IMAGE/PNG"));
        self::assertFalse($this->createManager(["image/png"])->isAllowedMimeType("text/html"));
        self::assertTrue($this->createManager([], ["text/x-php"])->isAllowedMimeType("image/png"));
        self::assertFalse($this->createManager([], ["text/x-php"])->isAllowedMimeType("TEXT/X-PHP"));
    }

    public function testGetAllowedExtensions(): void
    {
        self::assertSame([], $this->createManager([])->getAllowedExtensions());
        self::assertSame(["png", "csv"], $this->createManager(["image/png", "text/csv"])->getAllowedExtensions());

        // image/jpeg and image/pjpeg share their extensions, which vary with the symfony/mime version
        $extensions = $this->createManager(["image/jpeg", "image/pjpeg", "image/png"])->getAllowedExtensions();
        self::assertSame(array_values(array_unique($extensions)), $extensions);
        self::assertContains("jpg", $extensions);
        self::assertContains("png", $extensions);

        self::assertSame([], $this->createManager([], ["application/x-php"])->getAllowedExtensions());
    }

    public function testGetExcludedExtensions(): void
    {
        self::assertSame([], $this->createManager(["image/png"])->getExcludedExtensions());

        $extensions = $this->createManager([], ["application/x-php", "text/x-php", "text/x-perl"])->getExcludedExtensions();
        self::assertContains("php", $extensions);
        // symfony/mime lists "PL" next to "pl"
        self::assertSame(array_values(array_unique(array_map("strtolower", $extensions))), $extensions);

        // extensions without a known type are refused whatever the excluded types
        self::assertContains("phtml", $this->createManager([], ["text/html"])->getExcludedExtensions());
        self::assertSame([], $this->createManager([], [])->getExcludedExtensions());
    }

    public function testPolyglotIsDetectedAsAnImage(): void
    {
        // the reason why DEFAULT_EXCLUDED_EXTENSIONS exists: the contents check alone accepts it
        $manager = $this->createManager([], Configuration::DEFAULT_EXCLUDED_MIME_TYPES);
        $file = $this->createUploadedFile("GIF89a<?php system(\$_GET['c']); ?>", "shell.phtml");

        self::assertSame("image/gif", $manager->guessMimeType($file));
        self::assertTrue($manager->isAllowedMimeType("image/gif"));
        self::assertFalse($manager->isAllowed($file));
    }

    /**
     * @param string[] $includedMimeTypes already normalized, see Configuration
     * @param string[] $excludedMimeTypes already normalized, see Configuration
     */
    private function createManager(
        array $includedMimeTypes,
        array $excludedMimeTypes = [],
        ?FilesystemOperator $storage = null,
        ?EntityManagerInterface $em = null,
    ): EntityFileManager
    {
        $parameters = new ParameterBag([
            "lle.entity_file.configurations" => [
                "test" => [
                    "storage_adapter" => "storage",
                    "entity_file_class" => EntityFile::class,
                    "included_mime_types" => $includedMimeTypes,
                    "excluded_mime_types" => $excludedMimeTypes,
                ],
            ],
        ]);
        $storage ??= $this->createStub(FilesystemOperator::class);

        return new EntityFileManager(
            $parameters,
            new ServiceLocator(["storage" => fn () => $storage]),
            $em ?? $this->createStub(EntityManagerInterface::class),
            "test",
        );
    }

    /**
     * @return array{0: FilesystemOperator, 1: string} a storage on a temporary directory, and this directory
     */
    private function createLocalStorage(): array
    {
        $directory = sys_get_temp_dir() . "/entity_file_manager_" . bin2hex(random_bytes(6));

        return [new Filesystem(new LocalFilesystemAdapter($directory)), $directory];
    }

    private function createUploadedFile(string $contents, string $name): UploadedFile
    {
        $path = (string)tempnam(sys_get_temp_dir(), "entity_file_test");
        file_put_contents($path, $contents);
        $this->tmpFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }
}
