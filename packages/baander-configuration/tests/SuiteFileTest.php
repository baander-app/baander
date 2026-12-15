<?php

declare(strict_types=1);

namespace Baander\Configuration\Tests;

use Baander\Configuration\Suites\EntryKind;
use Baander\Configuration\Suites\SuiteFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuiteFileTest extends TestCase
{
    /**
     * @param list<array<string,mixed>> $suites
     * @return array<string,mixed>
     */
    private static function document(array $suites): array
    {
        return ['version' => 1, 'suites' => $suites];
    }

    public function testAHookResolvesToTheCommandPrefixWithItsIniSettings(): void
    {
        $file = SuiteFile::fromArray(self::document([
            ['id' => 'autoscaling-checkpoint', 'kind' => 'hook', 'php' => ['memory_limit' => '512M']],
        ]));
        $entryPoint = $file->entryPoint('autoscaling-checkpoint');
        self::assertSame(EntryKind::Hook, $entryPoint->kind);
        self::assertSame(
            [PHP_BINARY, '-d', 'memory_limit=512M', '/srv/baander/scripts/test.php', 'hook', 'autoscaling-checkpoint'],
            $entryPoint->argv('/srv/baander'),
        );
    }

    public function testEachKindStartsThroughItsSubcommand(): void
    {
        $file = SuiteFile::fromArray(self::document([
            ['id' => 'backend', 'kind' => 'suite'],
            ['id' => 'unit', 'kind' => 'preset'],
            ['id' => 'dsp-analysis', 'kind' => 'shell'],
            ['id' => 'operator-child', 'kind' => 'child'],
        ]));
        self::assertSame([PHP_BINARY, '/srv/baander/scripts/test.php', 'run', 'backend'], $file->entryPoint('backend')->argv('/srv/baander'));
        self::assertSame('run', $file->entryPoint('unit')->kind->subcommand());
        self::assertSame([PHP_BINARY, '/srv/baander/scripts/test.php', 'run', 'dsp-analysis'], $file->entryPoint('dsp-analysis')->argv('/srv/baander'));
        self::assertSame([PHP_BINARY, '/srv/baander/scripts/test.php', 'child', 'operator-child'], $file->entryPoint('operator-child')->argv('/srv/baander'));
        self::assertSame(['backend', 'unit', 'dsp-analysis', 'operator-child'], array_keys($file->entries));
    }

    public function testHooksAndChildrenAreLookedUpByTheirKind(): void
    {
        $file = SuiteFile::fromArray(self::document([
            ['id' => 'backend', 'kind' => 'suite'],
            ['id' => 'two-command-browser', 'kind' => 'hook'],
            ['id' => 'worker-operator-child', 'kind' => 'child'],
        ]));
        self::assertSame('two-command-browser', $file->hook('two-command-browser')->id);
        self::assertSame('worker-operator-child', $file->child('worker-operator-child')->id);
        foreach ([[$file->hook(...), 'backend', 'Test suite entry backend is a suite, not a hook.'], [$file->child(...), 'two-command-browser', 'Test suite entry two-command-browser is a hook, not a child.'], [$file->hook(...), 'nosuch', 'Unknown test suite entry: nosuch']] as [$lookup, $id, $message]) {
            try {
                $lookup($id);
                self::fail('Accepted ' . $id);
            } catch (InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testTheCatalogsAutoscalingHookStartsWithItsMemoryLimit(): void
    {
        self::assertSame(
            [PHP_BINARY, '-d', 'memory_limit=512M', '/srv/baander/scripts/test.php', 'hook', 'worker-autoscaling-checkpoint'],
            SuiteFile::load()->hook('worker-autoscaling-checkpoint')->argv('/srv/baander'),
        );
    }

    public function testAnEntryGivesTheSecondsItFixesAsItsBudget(): void
    {
        $file = SuiteFile::fromArray(self::document([
            ['id' => 'startup', 'kind' => 'suite', 'budget' => 40],
            ['id' => 'backend', 'kind' => 'suite', 'budget' => 'backend'],
            ['id' => 'unbounded', 'kind' => 'suite', 'budget' => null],
            ['id' => 'zero', 'kind' => 'suite', 'budget' => 0],
        ]));
        self::assertSame(40, $file->seconds('startup'));
        foreach (['backend', 'unbounded', 'zero'] as $id) {
            try {
                $file->seconds($id);
                self::fail('Gave seconds for ' . $id);
            } catch (InvalidArgumentException $error) {
                self::assertSame('Test suite ' . $id . ' fixes no budget in seconds.', $error->getMessage());
            }
        }
        $this->expectExceptionMessage('Unknown test suite entry: nosuch');
        $file->seconds('nosuch');
    }

    public function testTheCatalogFixesTheStartupAndHostCheckBudgets(): void
    {
        $file = SuiteFile::load();
        self::assertSame(40, $file->seconds('container-startup'));
        self::assertSame(120, $file->seconds('dev-environment-host'));
    }

    public function testAnUnknownIdFails(): void
    {
        $file = SuiteFile::fromArray(self::document([['id' => 'backend', 'kind' => 'suite']]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown test suite entry: two-command-browser');
        $file->entryPoint('two-command-browser');
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'duplicate id' => [
            self::document([['id' => 'backend', 'kind' => 'suite'], ['id' => 'backend', 'kind' => 'hook']]),
            'Duplicate test suite id: backend',
        ];
        yield 'unknown kind' => [self::document([['id' => 'backend', 'kind' => 'alias']]), 'Test suite backend: kind'];
        yield 'missing id' => [self::document([['kind' => 'suite']]), 'Test suite entry 1 needs'];
        yield 'uppercase id' => [self::document([['id' => 'Backend', 'kind' => 'suite']]), 'Test suite entry 1 needs'];
        yield 'ini list' => [self::document([['id' => 'backend', 'kind' => 'suite', 'php' => ['512M']]]), 'Test suite backend: php'];
        yield 'ini value with a space' => [
            self::document([['id' => 'backend', 'kind' => 'suite', 'php' => ['memory_limit' => '512 M']]]),
            'Test suite backend: invalid PHP ini setting memory_limit',
        ];
        yield 'ini directive with an equals sign' => [
            self::document([['id' => 'backend', 'kind' => 'suite', 'php' => ['memory_limit=1' => '512M']]]),
            'Test suite backend: invalid PHP ini setting',
        ];
        yield 'other version' => [['version' => 2, 'suites' => []], 'Unsupported test suite catalog version.'];
        yield 'suites as an object' => [['version' => 1, 'suites' => ['backend' => ['kind' => 'suite']]], 'must list its suites'];
    }

    /** @param array<string,mixed> $document */
    #[DataProvider('invalidDocuments')]
    public function testAnInvalidCatalogFailsNamingTheEntry(array $document, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        SuiteFile::fromArray($document);
    }

    public function testAnUnreadableCatalogFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot read configuration');
        SuiteFile::load(sys_get_temp_dir() . '/baander-missing-' . bin2hex(random_bytes(8)) . '.json');
    }

    public function testTheRepositoryCatalogResolvesTheAutoscalingMemoryLimit(): void
    {
        $file = SuiteFile::load();
        self::assertSame(['memory_limit' => '512M'], $file->entryPoint('worker-autoscaling')->ini);
        self::assertSame(EntryKind::Suite, $file->entryPoint('backend')->kind);
    }
}
