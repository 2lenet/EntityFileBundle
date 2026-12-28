<?php

namespace Lle\EntityFileBundle\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\EventListener\DeleteFilesWithEntityListener;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use Lle\EntityFileBundle\Tests\Fixtures\SoftDeletableReport;
use Psr\Log\LoggerInterface;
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
    /** @var object[] */
    private array $deletions = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . "/entity_file_listener_" . bin2hex(random_bytes(6));
        $this->storage = new Filesystem(new LocalFilesystemAdapter($this->directory));
        $this->storage->write("reports/1_scan.txt", "contents");

        $this->file = (new EntityFile())->setEntityId(7)->setConfigName("reports")->setPath("1_scan.txt");

        $this->repository = $this->createMock(EntityRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method("getRepository")->willReturn($this->repository);

        $this->deletions = [new Report(7)];
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method("getScheduledEntityDeletions")->willReturnCallback(fn () => $this->deletions);
        $this->em->method("getUnitOfWork")->willReturn($unitOfWork);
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

        $listener->onFlush(new OnFlushEventArgs($this->em));

        // the rows are not gone yet: the contents stay
        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));

        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertFalse($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testContentsAreKeptWithoutTheFlush(): void
    {
        $this->repository->method("findBy")->willReturn([$this->file]);

        $this->createListener()->onFlush(new OnFlushEventArgs($this->em));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testNothingIsRemovedWhenTheEntityIsNoLongerScheduledForDeletion(): void
    {
        // remove() then clear(), or persist(): the flush does not delete the entity
        $this->deletions = [];
        $this->repository->expects(self::never())->method("findBy");
        $listener = $this->createListener();

        $listener->onFlush(new OnFlushEventArgs($this->em));
        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testClearForgetsWhatWasCollected(): void
    {
        $this->repository->method("findBy")->willReturn([$this->file]);
        $listener = $this->createListener();

        $listener->onFlush(new OnFlushEventArgs($this->em));
        $listener->onClear(new OnClearEventArgs($this->em));
        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testWhatAFailedFlushLeftIsNotRemovedByTheNextOne(): void
    {
        $this->repository->method("findBy")->willReturn([$this->file]);
        $listener = $this->createListener();
        $listener->onFlush(new OnFlushEventArgs($this->em));
        // no postFlush: the flush failed. The next flush deletes nothing.
        $this->deletions = [];

        $listener->onFlush(new OnFlushEventArgs($this->em));
        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testAnotherEntityManagerIsNotAffected(): void
    {
        $this->repository->method("findBy")->willReturn([$this->file]);
        $listener = $this->createListener();
        $listener->onFlush(new OnFlushEventArgs($this->em));

        $listener->postFlush(new PostFlushEventArgs($this->createMock(EntityManagerInterface::class)));

        self::assertTrue($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testAnEntityFileRemovedByTheApplicationLosesItsContentsToo(): void
    {
        $this->deletions = [$this->file];
        $this->repository->expects(self::never())->method("findBy");
        $listener = $this->createListener();

        $listener->onFlush(new OnFlushEventArgs($this->em));
        $listener->postFlush(new PostFlushEventArgs($this->em));

        self::assertFalse($this->storage->fileExists("reports/1_scan.txt"));
    }

    public function testAnotherEntityIsIgnored(): void
    {
        $this->deletions = [new \stdClass()];
        $this->repository->expects(self::never())->method("findBy");
        $this->em->expects(self::never())->method("remove");

        $this->createListener()->onFlush(new OnFlushEventArgs($this->em));
    }

    public function testOptionDeleteWithEntityCanBeDisabled(): void
    {
        $this->repository->expects(self::never())->method("findBy");

        $this->createListener(["delete_with_entity" => false])->onFlush(new OnFlushEventArgs($this->em));
    }

    public function testASoftDeleteableEntityKeepsItsFiles(): void
    {
        $this->deletions = [new SoftDeletableReport(7)];
        $this->repository->expects(self::never())->method("findBy");

        $this->createListener(["class" => SoftDeletableReport::class])->onFlush(new OnFlushEventArgs($this->em));
    }

    public function testASoftDeleteableEntityAlreadyMarkedIsReallyDeletedWithItsFiles(): void
    {
        $report = new SoftDeletableReport(7);
        $report->deletedAt = new \DateTimeImmutable();
        $this->deletions = [$report];
        $this->repository->expects(self::once())->method("findBy")->willReturn([$this->file]);

        $this->createListener(["class" => SoftDeletableReport::class])->onFlush(new OnFlushEventArgs($this->em));
    }

    public function testAFileThatCannotBeRemovedIsLogged(): void
    {
        $this->deletions = [$this->file];
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method("delete")->willThrowException(new \RuntimeException("denied"));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method("warning");
        $listener = $this->createListener([], $storage, $logger);

        $listener->onFlush(new OnFlushEventArgs($this->em));
        $listener->postFlush(new PostFlushEventArgs($this->em));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createListener(
        array $options = [],
        ?FilesystemOperator $storage = null,
        ?LoggerInterface $logger = null,
    ): DeleteFilesWithEntityListener {
        $storage ??= $this->storage;
        $parameters = new ParameterBag(["lle.entity_file.configurations" => [
            "reports" => [
                "storage_adapter" => "storage",
                "class" => Report::class,
                "entity_file_class" => EntityFile::class,
            ] + $options,
        ]]);

        return new DeleteFilesWithEntityListener(
            $parameters,
            new EntityFileLoader($parameters, new ServiceLocator(["storage" => fn () => $storage]), $this->em, $logger),
        );
    }
}
