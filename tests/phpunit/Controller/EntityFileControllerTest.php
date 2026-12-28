<?php

namespace Lle\EntityFileBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Lle\EntityFileBundle\Controller\EntityFileController;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The files are only reachable through their parent entity: the application voters know the parent
 * (its client, its owner...), not the EntityFile.
 */
class EntityFileControllerTest extends TestCase
{
    private const CONFIG = "reports";
    private const FILE_ID = 12;
    private const REPORT_ID = 7;
    private const FILE_PATH = "1700000000_scan.txt";

    private string $directory;
    private FilesystemOperator $storage;
    private FilesystemOperator $localStorage;
    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $em;
    /** @var EntityRepository<EntityFileInterface>&MockObject */
    private EntityRepository $repository;
    private EntityFileController $controller;

    /** @var string[] roles granted on the parent entity, every role is granted on the EntityFile */
    private array $rolesGrantedOnReport = [];

    private ?Report $report;
    private EntityFile $entityFile;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . "/entity_file_controller_" . bin2hex(random_bytes(6));
        $this->localStorage = $this->storage = new Filesystem(new LocalFilesystemAdapter($this->directory));
        $this->storage->write(self::CONFIG . "/" . self::FILE_PATH, "contents");

        $this->report = new Report(self::REPORT_ID);
        $this->entityFile = (new EntityFile())
            ->setId(self::FILE_ID)
            ->setEntityId(self::REPORT_ID)
            ->setConfigName(self::CONFIG)
            ->setName("scan.txt")
            ->setPath(self::FILE_PATH)
            ->setMimeType("text/plain")
            ->setSize(8);

        $this->repository = $this->createMock(EntityRepository::class);
        $this->repository->method("find")->willReturnCallback(
            fn ($id) => (int)$id === self::FILE_ID ? $this->entityFile : null
        );
        $this->repository->method("findOneBy")->willReturnCallback(
            fn (array $criteria) => $criteria["path"] === self::FILE_PATH && $criteria["configName"] === self::CONFIG
                ? $this->entityFile
                : null
        );

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method("getRepository")->willReturn($this->repository);
        $this->em->method("find")->willReturnCallback(
            fn (string $class, $id) => $class === Report::class && (int)$id === self::REPORT_ID ? $this->report : null
        );

        $this->controller = $this->createController();
    }

    /**
     * @param array<string, mixed> $options options of the configuration, on top of the ones of the tests
     */
    private function createController(array $options = []): EntityFileController
    {
        $parameters = new ParameterBag([
            "lle.entity_file.configurations" => [
                self::CONFIG => $options + [
                    "storage_adapter" => "storage",
                    "class" => Report::class,
                    "entity_file_class" => EntityFile::class,
                    "role" => "ROLE_REPORT_READ",
                    "role_write" => "ROLE_REPORT_WRITE",
                    "role_delete" => "ROLE_REPORT_DELETE",
                    "disposition" => "inline",
                    "included_mime_types" => [],
                    "excluded_mime_types" => [],
                ],
            ],
        ]);
        $loader = new EntityFileLoader(
            $parameters,
            new ServiceLocator(["storage" => fn () => $this->storage]),
            $this->em,
        );

        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method("isGranted")->willReturnCallback(
            fn (mixed $attribute, mixed $subject = null) => $subject instanceof Report
                ? in_array($attribute, $this->rolesGrantedOnReport, true)
                : true
        );

        $container = new Container();
        $container->set("security.authorization_checker", $checker);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method("generate")->willReturn("/url");
        $container->set("router", $router);
        $container->set("form.factory", Forms::createFormFactoryBuilder()->addExtension(new HttpFoundationExtension())->getFormFactory());

        $controller = new EntityFileController($this->em, $loader);
        $controller->setContainer($container);

        return $controller;
    }

    protected function tearDown(): void
    {
        $this->localStorage->deleteDirectory(self::CONFIG);
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    // S1: reading and deleting a file are decided on its parent entity, not on the file alone

    #[DataProvider("provideActions")]
    public function testActionIsRefusedWhenTheParentIsNotGranted(string $action): void
    {
        $this->rolesGrantedOnReport = [];

        try {
            $this->callAction($action);
            self::fail("The file of an entity the user cannot access must be refused.");
        } catch (AccessDeniedException) {
            // expected
        }

        self::assertTrue($this->storage->fileExists(self::CONFIG . "/" . self::FILE_PATH));
    }

    #[DataProvider("provideActions")]
    public function testActionIsRefusedWhenTheParentIsGrantedAnotherRole(string $action): void
    {
        // each action has its own role, checked on the parent too
        $this->rolesGrantedOnReport = array_values(array_diff(
            ["ROLE_REPORT_READ", "ROLE_REPORT_WRITE", "ROLE_REPORT_DELETE"],
            [self::roleOf($action)],
        ));

        $this->expectException(AccessDeniedException::class);

        $this->callAction($action);
    }

    #[DataProvider("provideActions")]
    public function testActionIsAllowedWhenTheParentIsGranted(string $action): void
    {
        $this->rolesGrantedOnReport = [self::roleOf($action)];
        // A deletion removes the row and flushes: the contents are removed by DeleteFilesWithEntityListener
        $this->em->expects(self::isRead($action) ? self::never() : self::once())->method("remove")->with($this->entityFile);

        $response = $this->callAction($action);

        self::assertInstanceOf(self::isRead($action) ? StreamedResponse::class : Response::class, $response);
    }

    #[DataProvider("provideActions")]
    public function testActionIsNotFoundWhenTheParentNoLongerExists(string $action): void
    {
        $this->report = null;
        $this->rolesGrantedOnReport = [self::roleOf($action)];

        $this->expectException(NotFoundHttpException::class);

        $this->callAction($action);
    }

    public static function provideActions(): iterable
    {
        yield "read" => ["read"];
        yield "read by path" => ["readByPath"];
        yield "delete" => ["delete"];
        yield "delete by path" => ["deleteByPath"];
    }

    // S5: the response ends normally, whatever the kind of worker, and a lost file is a 404

    public function testReadSendsTheContentsAndClosesTheStream(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $stream = fopen("php://memory", "w+b");
        self::assertIsResource($stream);
        fwrite($stream, "contents");
        rewind($stream);

        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method("readStream")->willReturn($stream);
        $this->storage = $storage;

        $response = $this->createController()->read(self::CONFIG, self::FILE_ID);

        ob_start();
        try {
            // an exit() in the callback would stop PHPUnit here
            $response->sendContent();
        } finally {
            $output = ob_get_clean();
        }

        self::assertSame("contents", $output);
        self::assertFalse(is_resource($stream), "The stream must be closed once the response is sent.");
    }

    #[DataProvider("provideReadActions")]
    public function testReadOfAFileMissingFromTheStorageIsNotFound(string $action): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $this->storage->delete(self::CONFIG . "/" . self::FILE_PATH);

        $this->expectException(NotFoundHttpException::class);

        $this->callAction($action);
    }

    public static function provideReadActions(): iterable
    {
        yield "read" => ["read"];
        yield "read by path" => ["readByPath"];
    }

    // S4: the name is checked before anything is written, and no file is left without a row

    public function testAddFileRefusesAFileNameThatDoesNotFitInThePathColumn(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];

        $response = $this->callAddFile(str_repeat("a", 250) . ".txt");

        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
        self::assertLessThan(500, $response->getStatusCode());
        self::assertSame([], $this->storedPaths());
    }

    public function testAddFileRemovesTheStoredFileWhenTheDatabaseRefusesTheRow(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $this->em->method("flush")->willThrowException(new \RuntimeException("database is down"));

        try {
            $this->callAddFile("scan.txt");
        } catch (\RuntimeException) {
            // the failure may be reported or converted to a response, but nothing may stay on the disk
        }

        self::assertSame([], $this->storedPaths());
    }

    public function testAddFileRefusesAFileLargerThanMaxSize(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $controller = $this->createController(["max_size" => 4]);

        $response = $this->callAddFile("scan.txt", $controller);

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
        self::assertSame([], $this->storedPaths());
    }

    public function testAddFileAcceptsAFileOfExactlyMaxSize(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $controller = $this->createController(["max_size" => 8]);

        // 8 bytes: "contents"
        $response = $this->callAddFile("scan.txt", $controller);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testAddFileRefusesAFileWhenTheEntityHasReachedMaxFiles(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $this->repository->method("count")->with([
            "configName" => self::CONFIG,
            "entityId" => self::REPORT_ID,
        ])->willReturn(2);
        $controller = $this->createController(["max_files" => 2]);

        $response = $this->callAddFile("scan.txt", $controller);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame([], $this->storedPaths());
    }

    // L8: a refused upload says why, in the JSON that Dropzone displays

    public function testAddFileExplainsThatPostMaxSizeWasExceeded(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        // PHP drops the whole body: no file, no field, but a Content-Length
        $request = Request::create("/", "POST", [], [], [], ["CONTENT_LENGTH" => PHP_INT_MAX]);

        $response = $this->controller->addFile(self::CONFIG, self::REPORT_ID, $request);

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
        self::assertStringContainsString("too large", $this->errorOf($response));
        self::assertSame([], $this->storedPaths());
    }

    #[DataProvider("provideSizeErrors")]
    public function testAddFileExplainsThatUploadMaxFilesizeWasExceeded(int $error): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $file = new UploadedFile("/nowhere/scan.txt", "scan.txt", "text/plain", $error, true);

        $response = $this->controller->addFile(
            self::CONFIG,
            self::REPORT_ID,
            Request::create("/", "POST", [], [], ["file" => $file]),
        );

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
        self::assertStringContainsString("too large", $this->errorOf($response));
    }

    public static function provideSizeErrors(): iterable
    {
        yield "upload_max_filesize" => [UPLOAD_ERR_INI_SIZE];
        yield "MAX_FILE_SIZE of the form" => [UPLOAD_ERR_FORM_SIZE];
    }

    public function testAddFileReportsAnotherUploadErrorAsABadRequest(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];
        $file = new UploadedFile("/nowhere/scan.txt", "scan.txt", "text/plain", UPLOAD_ERR_PARTIAL, true);

        $response = $this->controller->addFile(
            self::CONFIG,
            self::REPORT_ID,
            Request::create("/", "POST", [], [], ["file" => $file]),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame("This file could not be uploaded.", $this->errorOf($response));
        self::assertSame([], $this->storedPaths());
    }

    public function testAddFileWithoutAFileIsABadRequestWithAMessage(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_WRITE"];

        $response = $this->controller->addFile(self::CONFIG, self::REPORT_ID, Request::create("/", "POST"));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame("This file could not be uploaded.", $this->errorOf($response));
    }

    // Headers of the downloaded file: what keeps an uploaded HTML or SVG from running on this domain

    public function testReadSendsTheHeadersOfAnInlineFile(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];

        $headers = $this->callAction("read")->headers;

        self::assertSame("text/plain", $headers->get("Content-Type"));
        self::assertSame("8", $headers->get("Content-Length"));
        self::assertSame("nosniff", $headers->get("X-Content-Type-Options"));
        self::assertSame("sandbox", $headers->get("Content-Security-Policy"));
        self::assertSame('inline; filename=scan.txt', $headers->get("Content-Disposition"));
    }

    public function testReadOfAPdfIsNotSandboxed(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $this->entityFile->setMimeType("application/pdf");

        $headers = $this->callAction("read")->headers;

        // Browsers refuse to display a PDF in a sandbox
        self::assertFalse($headers->has("Content-Security-Policy"));
        self::assertSame("nosniff", $headers->get("X-Content-Type-Options"));
    }

    public function testReadOfAFileOfAConfigurationWithAttachmentIsADownload(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $controller = $this->createController(["disposition" => "attachment"]);

        $response = $controller->read(self::CONFIG, self::FILE_ID);

        self::assertStringStartsWith("attachment;", (string)$response->headers->get("Content-Disposition"));
    }

    public function testReadOfAFileWhoseTypeIsNowRefusedIsOnlyOfferedAsADownload(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $controller = $this->createController(["excluded_mime_types" => ["text/plain"]]);

        $headers = $controller->read(self::CONFIG, self::FILE_ID)->headers;

        self::assertSame("application/octet-stream", $headers->get("Content-Type"));
        self::assertStringStartsWith("attachment;", (string)$headers->get("Content-Disposition"));
        self::assertSame("nosniff", $headers->get("X-Content-Type-Options"));
    }

    public function testReadKeepsTheOriginalNameOfTheFileInTheDisposition(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $this->entityFile->setName("Rapport été.txt");

        $disposition = (string)$this->callAction("read")->headers->get("Content-Disposition");

        // ASCII fallback, then the name as sent by the client in UTF-8
        self::assertStringContainsString('filename=Rapport-ete.txt', $disposition);
        self::assertStringContainsString("filename*=utf-8''Rapport%20%C3%A9t%C3%A9.txt", $disposition);
    }

    public function testReadOfAnotherConfigurationFileIsNotFound(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_READ"];
        $this->entityFile->setConfigName("another");

        $this->expectException(NotFoundHttpException::class);

        $this->callAction("read");
    }

    public function testDeleteRemovesTheRowAndTheStoredFile(): void
    {
        $this->rolesGrantedOnReport = ["ROLE_REPORT_DELETE"];
        $this->em->expects(self::once())->method("remove")->with($this->entityFile);

        $response = $this->callAction("delete");

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $this->storedPaths());
    }

    private function errorOf(Response $response): string
    {
        $data = json_decode((string)$response->getContent(), true);
        self::assertIsArray($data);

        return (string)($data["error"] ?? "");
    }

    private function callAction(string $action): Response
    {
        return match ($action) {
            "read" => $this->controller->read(self::CONFIG, self::FILE_ID),
            "readByPath" => $this->controller->readByPath(
                self::CONFIG,
                new Request(["path" => self::FILE_PATH]),
            ),
            "delete" => $this->controller->delete(self::CONFIG, self::FILE_ID),
            "deleteByPath" => $this->controller->deleteByPath(
                self::CONFIG,
                new Request(["path" => self::FILE_PATH]),
            ),
        };
    }

    private function callAddFile(string $clientName, ?EntityFileController $controller = null): Response
    {
        $path = (string)tempnam(sys_get_temp_dir(), "entity_file_upload");
        file_put_contents($path, "contents");
        $file = new UploadedFile($path, $clientName, "text/plain", null, true);

        try {
            return ($controller ?? $this->controller)->addFile(
                self::CONFIG,
                self::REPORT_ID,
                Request::create("/", "POST", [], [], ["file" => $file]),
            );
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return string[] the files of this configuration, but the one every test starts with
     */
    private function storedPaths(): array
    {
        $this->storage->delete(self::CONFIG . "/" . self::FILE_PATH);

        return $this->storage->listContents(self::CONFIG, true)
            ->filter(fn ($item) => $item->isFile())
            ->map(fn ($item) => $item->path())
            ->toArray();
    }

    private static function roleOf(string $action): string
    {
        return self::isRead($action) ? "ROLE_REPORT_READ" : "ROLE_REPORT_DELETE";
    }

    private static function isRead(string $action): bool
    {
        return str_starts_with($action, "read");
    }
}
