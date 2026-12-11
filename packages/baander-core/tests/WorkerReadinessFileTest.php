<?php

declare(strict_types=1);

namespace Baander\Core\Tests;

use Baander\Core\WorkerReadinessFile;
use Baander\Tests\Tooling\Support\WorkerReadinessArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The record's file on the IPC volume, and the strict reader for the tar stream `docker container cp` writes. */
final class WorkerReadinessFileTest extends TestCase
{
    private const string RECORD = '{"unit":"control","ready":true}';

    public function testTheRecordLivesInTheBootDirectoryOnTheIpcVolume(): void
    {
        $boot = str_repeat('a', 32);
        self::assertSame('/run/baander-worker/' . $boot . '/control-readiness.json', WorkerReadinessFile::path(WorkerReadinessFile::IPC_DIRECTORY, $boot, 'control'));
        self::assertSame('/tmp/ipc/' . $boot . '/execution-readiness.json', WorkerReadinessFile::path('/tmp/ipc/', $boot, 'execution'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidLocations(): iterable
    {
        yield 'a relative IPC directory' => ['run/baander-worker', str_repeat('a', 32), 'control'];
        yield 'a boot identity that is not 32 hexadecimal digits' => ['/run/baander-worker', 'saved-boot', 'control'];
        yield 'an upper-case boot identity' => ['/run/baander-worker', str_repeat('A', 32), 'control'];
        yield 'a unit that leaves the boot directory' => ['/run/baander-worker', str_repeat('a', 32), '../control'];
    }

    #[DataProvider('invalidLocations')]
    public function testARecordPathOutsideTheBootDirectoryIsRefused(string $directory, string $bootId, string $unit): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WorkerReadinessFile::path($directory, $bootId, $unit);
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptedArchives(): iterable
    {
        yield 'a regular file' => [WorkerReadinessArchive::of('control', self::RECORD), self::RECORD];
        yield 'a regular file with the pre-POSIX typeflag' => [WorkerReadinessArchive::patched(WorkerReadinessArchive::of('control', self::RECORD), 156, "\0"), self::RECORD];
        $bound = str_repeat('x', WorkerReadinessFile::MAX_BYTES);
        yield 'a record at the bound' => [WorkerReadinessArchive::of('control', $bound), $bound];
        yield 'more end blocks than two' => [WorkerReadinessArchive::of('control', self::RECORD) . str_repeat("\0", 1024), self::RECORD];
    }

    #[DataProvider('acceptedArchives')]
    public function testTheRecordIsTakenFromAnArchiveThatHoldsOnlyIt(string $archive, string $record): void
    {
        self::assertSame($record, WorkerReadinessFile::fromArchive($archive, 'control'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejectedArchives(): iterable
    {
        $valid = WorkerReadinessArchive::of('control', self::RECORD);
        yield 'one block' => [substr($valid, 0, 512), 'not one bounded file'];
        yield 'a partial block' => [substr($valid, 0, -1), 'not one bounded file'];
        yield 'more blocks than the bound allows' => [$valid . str_repeat("\0", 512 * 12), 'not one bounded file'];
        yield 'a header byte changed without its checksum' => [WorkerReadinessArchive::patched($valid, 136, '00000000001', checksum: false), 'regular file'];
        yield 'a non-octal checksum' => [WorkerReadinessArchive::patched($valid, 148, "00000x\0 ", checksum: false), 'header is malformed'];
        yield 'a hard link' => [WorkerReadinessArchive::patched($valid, 156, '1'), 'regular file'];
        yield 'a symbolic link' => [WorkerReadinessArchive::patched($valid, 156, '2'), 'regular file'];
        yield 'a directory' => [WorkerReadinessArchive::patched($valid, 156, '5'), 'regular file'];
        yield 'a PAX extended header' => [WorkerReadinessArchive::patched($valid, 156, 'x'), 'regular file'];
        yield 'another unit\'s record' => [WorkerReadinessArchive::of('execution', self::RECORD), 'regular file'];
        yield 'a name in the prefix field' => [WorkerReadinessArchive::patched($valid, 345, 'run/baander-worker'), 'regular file'];
        yield 'a non-octal size' => [WorkerReadinessArchive::patched($valid, 124, '0000000003x'), 'header is malformed'];
        yield 'an empty size' => [WorkerReadinessArchive::patched($valid, 124, str_repeat("\0", 12)), 'header is malformed'];
        yield 'a non-octal mode' => [WorkerReadinessArchive::patched($valid, 100, "000068\0"), 'header is malformed'];
        yield 'a record over the bound' => [WorkerReadinessArchive::of('control', str_repeat('x', WorkerReadinessFile::MAX_BYTES + 1)), 'oversized'];
        yield 'a record readable by the group' => [WorkerReadinessArchive::of('control', self::RECORD, 0640), 'open to other users'];
        yield 'a record readable by others' => [WorkerReadinessArchive::of('control', self::RECORD, 0604), 'open to other users'];
        yield 'a size larger than the data' => [WorkerReadinessArchive::patched($valid, 124, sprintf('%011o', 2000)), 'ends before its record'];
        yield 'no end blocks' => [substr($valid, 0, -1024), 'ends before its record'];
        yield 'one end block' => [substr($valid, 0, -512), 'ends before its record'];
        yield 'a size smaller than the data' => [WorkerReadinessArchive::patched($valid, 124, sprintf('%011o', 10)), 'more than the record'];
        yield 'a second file' => [substr($valid, 0, -1024) . WorkerReadinessArchive::of('control', '{}'), 'more than the record'];
    }

    #[DataProvider('rejectedArchives')]
    public function testAnArchiveThatHoldsAnythingElseIsRejected(string $archive, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        WorkerReadinessFile::fromArchive($archive, 'control');
    }
}
