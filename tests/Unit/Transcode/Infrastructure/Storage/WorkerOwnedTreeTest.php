<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Storage;

use App\Transcode\Infrastructure\Storage\WorkerOwnedTree;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTreeRemovalException;
use PHPUnit\Framework\TestCase;

final class WorkerOwnedTreeTest extends TestCase
{
    /** A directory name long enough that twenty-one levels pass PHP's path limit. */
    private const int LEVEL_NAME_BYTES = 200;
    private const int DEEP_LEVELS = 24;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-worker-owned-tree-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/tree', 0o700, true);
    }

    protected function tearDown(): void
    {
        @chmod($this->root, 0o700);
        self::shell('chmod -R u+rwx -- "$1" 2>/dev/null; rm -rf -- "$1"', $this->root);
    }

    public function testEveryEntryOccupiesAtLeastOneBlockAndItsAllocation(): void
    {
        mkdir($this->root . '/tree/cache');
        touch($this->root . '/tree/cache/empty');
        file_put_contents($this->root . '/tree/store', str_repeat('s', 10_000));

        $bytes = WorkerOwnedTree::bytes($this->root . '/tree');

        self::assertGreaterThanOrEqual(2 * WorkerOwnedTree::ENTRY_BYTES + 10_000, $bytes);
        self::assertSame(
            self::occupied($this->root . '/tree/cache') + self::occupied($this->root . '/tree/cache/empty') + self::occupied($this->root . '/tree/store'),
            $bytes,
        );
        self::assertSame(10_000, WorkerOwnedTree::fileBytes($this->root . '/tree'));
    }

    public function testSpacePreallocatedPastAFilesSizeCounts(): void
    {
        $file = $this->root . '/tree/preallocated';
        touch($file);
        if (self::shell('fallocate --keep-size -l 8M -- "$1"', $file) !== 0) {
            self::markTestSkipped('This file system does not preallocate.');
        }
        clearstatcache();
        self::assertSame(0, filesize($file));

        self::assertGreaterThanOrEqual(8 * 1024 * 1024, WorkerOwnedTree::bytes($this->root . '/tree'));
        self::assertSame(0, WorkerOwnedTree::fileBytes($this->root . '/tree'), 'The sweep reports file sizes.');
    }

    public function testTheCountStopsOncePastTheLimit(): void
    {
        for ($file = 1; $file <= 10; ++$file) {
            touch($this->root . '/tree/' . $file);
        }

        self::assertSame(3 * WorkerOwnedTree::ENTRY_BYTES, WorkerOwnedTree::bytes($this->root . '/tree', 2 * WorkerOwnedTree::ENTRY_BYTES));
    }

    public function testALinkCountsAsItselfAndIsNeverFollowed(): void
    {
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/large', str_repeat('o', 20_000));
        symlink($this->root . '/outside', $this->root . '/tree/directory-link');
        symlink($this->root . '/outside/large', $this->root . '/tree/file-link');

        self::assertSame(2 * WorkerOwnedTree::ENTRY_BYTES, WorkerOwnedTree::bytes($this->root . '/tree'));
        self::assertSame(0, WorkerOwnedTree::fileBytes($this->root . '/tree'));

        WorkerOwnedTree::remove($this->root . '/tree');

        self::assertDirectoryDoesNotExist($this->root . '/tree');
        self::assertFileExists($this->root . '/outside/large', 'Removing the tree removes the links, not their targets.');
    }

    public function testARootThatIsALinkIsLeftAloneAndSoIsItsTarget(): void
    {
        file_put_contents($this->root . '/tree/kept', 'k');
        symlink($this->root . '/tree', $this->root . '/link');

        WorkerOwnedTree::remove($this->root . '/link');

        self::assertTrue(is_link($this->root . '/link'));
        self::assertFileExists($this->root . '/tree/kept');
        self::assertSame(0, WorkerOwnedTree::bytes($this->root . '/link'));
    }

    public function testDirectoriesWithoutReadOrSearchPermissionAreOpenedFirst(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Directory modes do not bind root.');
        }
        mkdir($this->root . '/tree/unreadable/nested', 0o700, true);
        file_put_contents($this->root . '/tree/unreadable/nested/file', 'abc');
        chmod($this->root . '/tree/unreadable/nested', 0o100);
        chmod($this->root . '/tree/unreadable', 0o300);
        self::assertFalse(@scandir($this->root . '/tree/unreadable'), 'The owner cannot list the directory as created.');

        self::assertSame(3, WorkerOwnedTree::fileBytes($this->root . '/tree'));
        WorkerOwnedTree::remove($this->root . '/tree');

        self::assertDirectoryDoesNotExist($this->root . '/tree');
    }

    public function testATreeDeeperThanPhpCanAddressIsPastAnyLimit(): void
    {
        $this->deepTree();

        self::assertGreaterThan(1_073_741_824, WorkerOwnedTree::bytes($this->root . '/tree', 1_073_741_824));
        self::assertSame(PHP_INT_MAX, WorkerOwnedTree::bytes($this->root . '/tree'));
    }

    public function testATreeDeeperThanPhpCanAddressIsRemoved(): void
    {
        $this->deepTree();

        WorkerOwnedTree::remove($this->root . '/tree');

        self::assertDirectoryDoesNotExist($this->root . '/tree');
    }

    public function testADeepTreeWithClosedDirectoriesAtSeveralDepthsIsRemoved(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Directory modes do not bind root.');
        }
        $this->deepTree(closedDepths: [22, 12, 3]);

        WorkerOwnedTree::remove($this->root . '/tree');

        self::assertDirectoryDoesNotExist($this->root . '/tree');
    }

    public function testARootThatCannotBeRemovedThrowsAndNamesIt(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Directory modes do not bind root.');
        }
        file_put_contents($this->root . '/tree/kept', 'k');
        // Stands in for a read-only mount: the root's parent refuses the unlink.
        chmod($this->root, 0o500);

        try {
            WorkerOwnedTree::remove($this->root . '/tree');
            self::fail('A root that is still there afterwards is reported.');
        } catch (WorkerOwnedTreeRemovalException $failure) {
            self::assertSame($this->root . '/tree', $failure->root);
            self::assertStringContainsString($this->root . '/tree', $failure->getMessage());
        }
        self::assertDirectoryExists($this->root . '/tree');
    }

    public function testADirectoryWithVeryManyEntriesIsWalkedAndRemovedWithinTheJobsMemory(): void
    {
        $tree = $this->root . '/tree';
        // xargs -s keeps each touch command line under the 64 KiB that MediaControlObservation reads
        // from every process in the container this test shares.
        self::assertSame(0, self::shell(
            'cd -- "$1" && seq -w 1 300000 | sed "s/^/$(printf "n%.0s" $(seq 1 249))/" | xargs -s 32768 touch',
            $tree,
        ), 'The test creates 300,000 entries with 255-byte names.');

        $script = <<<'PHP'
            require $argv[1];
            $tree = $argv[2];
            $bytes = App\Transcode\Infrastructure\Storage\WorkerOwnedTree::bytes($tree);
            $files = App\Transcode\Infrastructure\Storage\WorkerOwnedTree::fileBytes($tree);
            App\Transcode\Infrastructure\Storage\WorkerOwnedTree::remove($tree);
            echo json_encode([$bytes, $files, file_exists($tree)]);
            PHP;
        $output = [];
        exec(sprintf(
            '%s -d memory_limit=64M -r %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script),
            escapeshellarg(dirname(__DIR__, 5) . '/vendor/autoload.php'),
            escapeshellarg($tree),
        ), $output, $code);

        self::assertSame(0, $code, implode("\n", $output));
        $result = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([300_000 * WorkerOwnedTree::ENTRY_BYTES, 0, false], $result);
    }

    public function testAMissingRootIsEmptyAndAlreadyRemoved(): void
    {
        self::assertSame(0, WorkerOwnedTree::bytes($this->root . '/missing'));
        WorkerOwnedTree::remove($this->root . '/missing');

        self::assertDirectoryDoesNotExist($this->root . '/missing');
    }

    /**
     * A chain of directories below the tree whose full path passes PHP's path limit, with one
     * file at the bottom. PHP cannot create it, so a shell descends one level at a time.
     *
     * @param list<int> $closedDepths levels left with mode 0, deepest first
     */
    private function deepTree(array $closedDepths = []): void
    {
        $script = <<<'SH'
            name=$(printf 'd%.0s' $(seq 1 "$2"))
            cd -- "$1" || exit 1
            for level in $(seq 1 "$3"); do mkdir "$name" && cd "$name" || exit 1; done
            printf 'bottom' > file || exit 1
            root=$1
            shift 3
            for depth in "$@"; do
                cd -- "$root" || exit 1
                for level in $(seq 1 $((depth - 1))); do cd "$name" || exit 1; done
                chmod 0 "$name" || exit 1
            done
            SH;
        $arguments = [$this->root . '/tree', (string) self::LEVEL_NAME_BYTES, (string) self::DEEP_LEVELS, ...array_map(strval(...), $closedDepths)];
        exec(
            sprintf('bash -c %s bash %s', escapeshellarg($script), implode(' ', array_map(escapeshellarg(...), $arguments))),
            result_code: $code,
        );
        self::assertSame(0, $code, 'The deep tree was built.');
        self::assertGreaterThan(PHP_MAXPATHLEN, strlen($this->root . '/tree') + self::DEEP_LEVELS * (self::LEVEL_NAME_BYTES + 1));
    }

    private static function occupied(string $path): int
    {
        $stat = lstat($path);
        self::assertIsArray($stat);

        return max($stat['size'], $stat['blocks'] * 512, WorkerOwnedTree::ENTRY_BYTES);
    }

    private static function shell(string $script, string $argument): int
    {
        exec(sprintf('bash -c %s bash %s', escapeshellarg($script), escapeshellarg($argument)), result_code: $code);

        return $code;
    }
}
