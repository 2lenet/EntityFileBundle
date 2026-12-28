<?php

namespace Lle\EntityFileBundle\Tests\DependencyInjection;

use Lle\EntityFileBundle\DependencyInjection\Configuration;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Tests\Fixtures\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    public function testMimeTypesAreNormalized(): void
    {
        $config = $this->process(["included_mime_types" => [" Image/PNG ", "text/csv"]]);
        self::assertSame(["image/png", "text/csv"], $config["included_mime_types"]);

        $config = $this->process(["excluded_mime_types" => [" Text/X-PHP "]]);
        self::assertSame(["text/x-php"], $config["excluded_mime_types"]);
    }

    public function testSizeAndNumberOfFilesAreNotLimitedByDefault(): void
    {
        $config = $this->process([]);

        self::assertNull($config["max_size"]);
        self::assertNull($config["max_files"]);
    }

    public function testSizeAndNumberOfFilesCanBeLimited(): void
    {
        $config = $this->process(["max_size" => 5242880, "max_files" => 3]);

        self::assertSame(5242880, $config["max_size"]);
        self::assertSame(3, $config["max_files"]);
    }

    #[DataProvider("provideInvalidLimits")]
    public function testLimitsMustBePositiveIntegers(string $option, mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([$option => $value]);
    }

    public static function provideInvalidLimits(): iterable
    {
        yield "max_size 0" => ["max_size", 0];
        yield "max_size negative" => ["max_size", -1];
        yield "max_size text" => ["max_size", "5M"];
        yield "max_files 0" => ["max_files", 0];
    }

    public function testExecutableTypesAreExcludedByDefault(): void
    {
        $config = $this->process([]);

        self::assertSame([], $config["included_mime_types"]);
        self::assertSame(Configuration::DEFAULT_EXCLUDED_MIME_TYPES, $config["excluded_mime_types"]);
        self::assertContains("application/x-php", $config["excluded_mime_types"]);
        self::assertContains("application/sql", $config["excluded_mime_types"]);
    }

    public function testIncludedMimeTypesReplaceTheDefaultExclusions(): void
    {
        $config = $this->process(["included_mime_types" => ["text/csv"]]);

        self::assertSame(["text/csv"], $config["included_mime_types"]);
        self::assertSame([], $config["excluded_mime_types"]);
    }

    public function testExcludedMimeTypesCanBeOverridden(): void
    {
        $config = $this->process(["excluded_mime_types" => ["text/x-php"]]);

        self::assertSame([], $config["included_mime_types"]);
        self::assertSame(["text/x-php"], $config["excluded_mime_types"]);
    }

    public function testEmptyExcludedMimeTypesAcceptEveryType(): void
    {
        $config = $this->process(["excluded_mime_types" => []]);

        self::assertSame([], $config["included_mime_types"]);
        self::assertSame([], $config["excluded_mime_types"]);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider("provideBothMimeTypeLists")]
    public function testIncludedAndExcludedMimeTypesCannotBeUsedTogether(array $options): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage("Configuration \"test\"");

        $this->process($options);
    }

    public static function provideBothMimeTypeLists(): iterable
    {
        yield "both filled" => [["included_mime_types" => ["image/png"], "excluded_mime_types" => ["text/x-php"]]];
        // declaring a key counts, even empty
        yield "both empty" => [["included_mime_types" => [], "excluded_mime_types" => []]];
        yield "dashed keys" => [["included-mime-types" => ["image/png"], "excluded-mime-types" => ["text/x-php"]]];
    }

    public function testUnknownIncludedMimeTypeIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage("image/jpg");

        $this->process(["included_mime_types" => ["image/png", "image/jpg"]]);
    }

    public function testUnknownExcludedMimeTypeIsAccepted(): void
    {
        // finfo detects PHP as text/x-php, a type symfony/mime has no extension for
        $config = $this->process(["excluded_mime_types" => ["text/x-php"]]);

        self::assertSame(["text/x-php"], $config["excluded_mime_types"]);
    }

    public function testRolesDefaultToRoleUser(): void
    {
        $config = $this->process([]);

        self::assertSame("ROLE_USER", $config["role"]);
        self::assertSame("ROLE_USER", $config["role_write"]);
        self::assertSame("ROLE_USER", $config["role_delete"]);
    }

    public function testDispositionIsInlineByDefaultAndCanBeAttachment(): void
    {
        self::assertSame("inline", $this->process([])["disposition"]);
        self::assertSame("attachment", $this->process(["disposition" => "attachment"])["disposition"]);
    }

    public function testUnknownDispositionIsRefusedWhenTheConfigurationIsLoaded(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(["disposition" => "download"]);
    }

    public function testFilesAreDeletedWithTheirEntityByDefault(): void
    {
        self::assertTrue($this->process([])["delete_with_entity"]);
        self::assertFalse($this->process(["delete_with_entity" => false])["delete_with_entity"]);
    }

    public function testUnknownClassIsRefusedWhenTheConfigurationIsLoaded(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage("App\\Entity\\Missing");

        $this->process(["class" => "App\\Entity\\Missing"]);
    }

    public function testInterfaceIsAcceptedAsClass(): void
    {
        // resolved by Doctrine (resolve_target_entities), as Hermes does for its templates
        self::assertSame(EntityFileInterface::class, $this->process(["class" => EntityFileInterface::class])["class"]);
    }

    #[DataProvider("provideInvalidEntityFileClasses")]
    public function testEntityFileClassMustImplementTheInterface(string $class): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(["entity_file_class" => $class]);
    }

    public static function provideInvalidEntityFileClasses(): iterable
    {
        yield "missing class" => ["App\\Entity\\MissingFile"];
        yield "class without the interface" => [Report::class];
    }

    public function testRolesAreIndependent(): void
    {
        $config = $this->process(["role_write" => "ROLE_EDITOR", "role_delete" => "ROLE_ADMIN"]);

        self::assertSame("ROLE_USER", $config["role"]);
        self::assertSame("ROLE_EDITOR", $config["role_write"]);
        self::assertSame("ROLE_ADMIN", $config["role_delete"]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed> the "test" configuration
     */
    private function process(array $options): array
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            "configurations" => [
                "test" => $options + ["class" => Report::class],
            ],
        ]]);

        return $config["configurations"]["test"];
    }
}
