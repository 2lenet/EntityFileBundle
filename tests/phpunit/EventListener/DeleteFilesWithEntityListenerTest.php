<?php

namespace Lle\EntityFileBundle\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\EventListener\DeleteFilesWithEntityListener;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;

class DeleteFilesWithEntityListenerTest extends TestCase
{
    private string $directory;
    private FilesystemOperator $storage;
    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $em;
    /** @var EntityRepository<EntityFile>&MockObject */
    private EntityRepository $repository;
    private EntityFile $file;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . "/entity_file_listener_" . bin2hex(random_bytes(6));
        $this->storage = new Filesystem(new LocalFilesystemAdapter($this->directory));
        $this->storage->write("reports/1_scan.txt", "contents");

        $this->file = (new EntityFile())->setEntityId(7)->setConfigName("reports")->setPath("1_scan.txt");

        $this->repository = $this->createMock(EntityRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method("getRepository")->willReturn($this->repository);
    }

    protected function tearDown(): void
    {
        $this->storage->deleteDirectory("reports");
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testFilesOfARemovedEntityAreRemovedWithItAndTheirContentsAfterTheFlush(): void
    {
        $this->repository->expects(self::once())->method("findBy")
            ->with(["configName" => "reports", "entityId" => 7])
            ->willReturn([$this->file]);
        $this->em->expects(self::once())->method("remove")->with($this->file);
        $listener = $this->createListener();

        $listener->preRemove(new PreRemoveEventArgs(new Report(7), $this->em));

        // the rows are not gone yet: the contents stay
        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));

        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertFalse($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testContentsAreKeptWithoutTheFlush(): void
    {
        $this->repository->method("findBy")->willReturn([$this->file]);
        $listener = $this->createListener();

        $listener->preRemove(new PreRemoveEventArgs(new Report(7), $this->em));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testAnotherEntityIsIgnored(): void
    {
        $this->repository->expects(self::never())->method("findBy");
        $this->em->expects(self::never())->method("remove");

        $this->createListener()->preRemove(new PreRemoveEventArgs(new \stdClass(), $this->em));
    }

    public function testOptionDeleteWithEntityCanBeDisabled(): void
    {
        $this->repository->expects(self::never())->method("findBy");

        $this->createListener(["delete_with_entity" => false])
            ->preRemove(new PreRemoveEventArgs(new Report(7), $this->em));
    }

    public function testEntityFileItselfIsIgnored(): void
    {
        $this->repository->expects(self::never())->method("findBy");

        $this->createListener()->preRemove(new PreRemoveEventArgs($this->file, $this->em));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createListener(array $options = []): DeleteFilesWithEntityListener
    {
        return new DeleteFilesWithEntityListener(
            new ParameterBag(["lle.entity_file.configurations" => [
                "reports" => [
                    "storage_adapter" => "storage",
                    "class" => Report::class,
                    "entity_file_class" => EntityFile::class,
                ] + $options,
            ]]),
            new ServiceLocator(["storage" => fn () => $this->storage]),
        );
    }
}
