<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Storage;

use App\Transcode\Infrastructure\Storage\WorkerOwnedTree;
use PHPUnit\Framework\TestCase;

final class WorkerOwnedTreeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-worker-owned-tree-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/tree', 0o700, true);
    }

    protected function tearDown(): void
    {
        WorkerOwnedTree::remove($this->root);
    }

    public function testEveryEntryOccupiesAtLeastOneBlock(): void
    {
        mkdir($this->root . '/tree/cache');
        touch($this->root . '/tree/cache/empty');
        file_put_contents($this->root . '/tree/store', str_repeat('s', 10_000));

        self::assertSame(2 * WorkerOwnedTree::ENTRY_BYTES + 10_000, WorkerOwnedTree::bytes($this->root . '/tree'));
        self::assertSame(10_000, WorkerOwnedTree::fileBytes($this->root . '/tree'));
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

    public function testAMissingRootIsEmptyAndAlreadyRemoved(): void
    {
        self::assertSame(0, WorkerOwnedTree::bytes($this->root . '/missing'));
        WorkerOwnedTree::remove($this->root . '/missing');

        self::assertDirectoryDoesNotExist($this->root . '/missing');
    }
}
