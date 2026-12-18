<?php

namespace Lle\EntityFileBundle\Tests\Crudit;

use Lle\CruditBundle\Brick\AbstractBasicBrickFactory;
use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Contracts\DatasourceInterface;
use Lle\CruditBundle\Dto\Path;
use Lle\CruditBundle\Resolver\ResourceResolver;
use Lle\EntityFileBundle\Crudit\Brick\EntityFileBrickConfig;
use Lle\EntityFileBundle\Crudit\Brick\EntityFileBrickFactory;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The brick lists the files of the entity of the page, with the same rules as the routes of the controller.
 */
class EntityFileBrickFactoryTest extends TestCase
{
    private const CONFIG = "reports";

    /** @var string[] roles granted on the parent entity */
    private array $granted = [];

    /** @var array<string, int> role => id of the file the voter refuses it on */
    private array $refusedOnFiles = [];

    private ?int $maxSize = null;

    private Report $report;

    /** @var EntityFile[] */
    private array $files = [];

    protected function setUp(): void
    {
        if (!class_exists(AbstractBasicBrickFactory::class)) {
            self::markTestSkipped("2lenet/crudit-bundle is not installed.");
        }

        $this->report = new Report(7);
        $this->files = [
            $this->createFile(1, "scan.pdf", "application/pdf"),
            $this->createFile(2, "logo.png", "image/png"),
        ];
    }

    public function testTheFilesAreListedWithTheirLinks(): void
    {
        $this->granted = ["ROLE_REPORT_READ"];

        $files = $this->buildData()["files"];

        self::assertCount(2, $files);
        self::assertSame("scan.pdf", $files[0]["name"]);
        self::assertSame("/readbypath/1_scan.pdf", $files[0]["url"]);
        self::assertSame("/deletebypath/1_scan.pdf", $files[0]["deleteUrl"]);
        self::assertTrue($files[0]["disablePreview"]);
        self::assertFalse($files[0]["resizeThumbnail"]);
        self::assertTrue($files[1]["resizeThumbnail"], "Images have a thumbnail.");
        self::assertFalse($files[1]["disablePreview"]);
    }

    public function testNoFileIsListedWithoutTheReadRoleOnTheParent(): void
    {
        $this->granted = ["ROLE_REPORT_WRITE", "ROLE_REPORT_DELETE"];

        self::assertSame([], $this->buildData()["files"]);
    }

    public function testAFileRefusedByTheVoterIsNotListed(): void
    {
        $this->granted = ["ROLE_REPORT_READ"];
        $this->refusedOnFiles = ["ROLE_REPORT_READ" => 1];

        $files = $this->buildData()["files"];

        self::assertCount(1, $files);
        self::assertSame("logo.png", $files[0]["name"]);
    }

    /**
     * @param string[] $granted
     */
    #[DataProvider("provideRoles")]
    public function testTheDropzoneFollowsTheWriteAndDeleteRoles(array $granted, bool $canWrite, bool $canDelete): void
    {
        $this->granted = $granted;

        $data = $this->buildData();

        self::assertSame($canWrite, $data["canWrite"]);
        self::assertSame($canDelete, $data["canDelete"]);
    }

    public static function provideRoles(): iterable
    {
        yield "read only" => [["ROLE_REPORT_READ"], false, false];
        yield "write only" => [["ROLE_REPORT_WRITE"], true, false];
        yield "delete only" => [["ROLE_REPORT_DELETE"], false, true];
        yield "all" => [["ROLE_REPORT_READ", "ROLE_REPORT_WRITE", "ROLE_REPORT_DELETE"], true, true];
    }

    public function testTheDropzoneAnnouncesTheSmallerOfMaxSizeAndThePhpLimit(): void
    {
        $this->granted = ["ROLE_REPORT_READ"];
        $phpLimit = UploadedFile::getMaxFilesize();

        $this->maxSize = 1048576;
        self::assertSame(1.0, $this->buildData()["maxFilesize"]);

        // a "max_size" above the limit of PHP would promise what PHP refuses
        $this->maxSize = (int)$phpLimit * 10;
        self::assertSame(floor($phpLimit / 1048576 * 100) / 100, $this->buildData()["maxFilesize"]);
    }

    public function testTheDropzoneAnnouncesNothingWhenNothingLimitsTheSize(): void
    {
        if (UploadedFile::getMaxFilesize() < PHP_INT_MAX) {
            self::markTestSkipped("PHP limits the size of an upload.");
        }
        $this->granted = ["ROLE_REPORT_READ"];

        self::assertNull($this->buildData()["maxFilesize"]);
    }

    public function testTheBrickSupportsItsOwnConfiguration(): void
    {
        self::assertTrue($this->createFactory()->support(EntityFileBrickConfig::new(self::CONFIG)));
    }

    public function testAcceptedFilesAreTheAllowedExtensionsInDropzoneFormat(): void
    {
        $this->granted = ["ROLE_REPORT_READ"];

        // no "included_mime_types": the server alone decides
        self::assertSame("", $this->buildData()["acceptedFiles"]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildData(): array
    {
        $crudConfig = $this->createStub(CrudConfigInterface::class);
        $crudConfig->method("getPath")->willReturn(Path::new("brick_route"));
        $datasource = $this->createStub(DatasourceInterface::class);
        $datasource->method("get")->willReturn($this->report);
        $crudConfig->method("getDatasource")->willReturn($datasource);

        $config = EntityFileBrickConfig::new(self::CONFIG);
        $config->setCrudConfig($crudConfig);
        $config->setId("files");

        return $this->createFactory()->buildView($config)->getData();
    }

    private function createFactory(): EntityFileBrickFactory
    {
        $request = new Request([], [], ["id" => 7]);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $loader = $this->createStub(EntityFileLoader::class);
        $loader->method("get")->willReturn($this->createManager());

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method("generate")->willReturnCallback(
            fn (string $name, array $parameters) => "/" . str_replace("lle_entityfile_entityfile_", "", $name) . "/" . $parameters["path"]
        );

        $security = $this->createStub(Security::class);
        $security->method("isGranted")->willReturnCallback(function (mixed $attribute, mixed $subject = null): bool {
            if ($subject instanceof EntityFile) {
                return ($this->refusedOnFiles[$attribute] ?? null) !== $subject->getId();
            }

            return in_array($attribute, $this->granted, true);
        });

        return new EntityFileBrickFactory(
            $this->createStub(ResourceResolver::class),
            $requestStack,
            $loader,
            $router,
            $security,
        );
    }

    private function createManager(): EntityFileManager
    {
        $manager = $this->createStub(EntityFileManager::class);
        $manager->method("getConfig")->willReturn([
            "role" => "ROLE_REPORT_READ",
            "role_write" => "ROLE_REPORT_WRITE",
            "role_delete" => "ROLE_REPORT_DELETE",
        ]);
        $manager->method("get")->willReturn($this->files);
        $manager->method("getAllowedExtensions")->willReturn([]);
        $manager->method("getMaxSize")->willReturn($this->maxSize);

        return $manager;
    }

    private function createFile(int $id, string $name, string $mimeType): EntityFile
    {
        return (new EntityFile())
            ->setId($id)
            ->setEntityId(7)
            ->setConfigName(self::CONFIG)
            ->setName($name)
            ->setPath($id . "_" . $name)
            ->setMimeType($mimeType)
            ->setSize(10);
    }
}
