<?php

declare(strict_types=1);

namespace Baander\DevDependencies\Tests;

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The FFmpeg image's fetch script, run against archives that `file://` addresses name. */
final class FetchSourcesTest extends TestCase
{
    private const string PINNED = 'the pinned archive';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-fetch-sources-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory . '/pinned', self::PINNED);
        file_put_contents($this->directory . '/changed', 'other bytes');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @param non-empty-list<string> $addresses */
    #[DataProvider('servedArchives')]
    public function testAnArchiveComesFromTheFirstAddressThatServesItsHash(array $addresses): void
    {
        $result = $this->fetch($addresses);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringEqualsFile($this->directory . '/packages/tool-1.0.tar.gz', self::PINNED);
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function servedArchives(): iterable
    {
        yield 'one address' => [['pinned']];
        yield 'the first address is gone' => [['missing', 'pinned']];
        yield 'the first address serves other bytes' => [['changed', 'pinned']];
        yield 'only the third address serves it' => [['missing', 'changed', 'pinned']];
    }

    /** @param non-empty-list<string> $addresses */
    #[DataProvider('unservedArchives')]
    public function testAnArchiveThatNoAddressServesStopsTheBuild(array $addresses): void
    {
        $result = $this->fetch($addresses);

        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('tool-1.0.tar.gz: file://' . $this->directory . '/' . array_last($addresses), $result->stderr);
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function unservedArchives(): iterable
    {
        yield 'one address with other bytes' => [['changed']];
        yield 'two addresses, neither with the pinned bytes' => [['missing', 'changed']];
    }

    /** @param non-empty-list<string> $addresses */
    private function fetch(array $addresses): ProcessResult
    {
        $urls = array_map(fn(string $name): string => 'file://' . $this->directory . '/' . $name, $addresses);
        $manifest = $this->directory . '/sources.txt';
        file_put_contents($manifest, "# <file> <pin> <address>...\n\ntool-1.0.tar.gz sha256:" . hash('sha256', self::PINNED) . ' ' . implode(' ', $urls) . "\n");
        $script = dirname(__DIR__, 3) . '/docker/ffmpeg/build-script/fetch-sources.sh';
        $executor = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        try {
            return $executor->run(new ProcessSpec(['bash', $script, $manifest, $this->directory . '/packages']), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
    }
}
