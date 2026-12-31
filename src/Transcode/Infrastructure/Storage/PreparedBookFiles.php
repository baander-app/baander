<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\PreparedBookCacheUsage;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use App\Transcode\Application\Port\PreparedBookCacheInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A folder for each prepared book below `prepared-books/` in the converted-media storage. Its name holds a
 * digest over the library and the content of the file, and the version of the rules by which it was prepared,
 * so a folder is right for as long as it is there, and it is there whole or not at all.
 */
#[AsAlias(PreparedBookCacheInterface::class)]
final readonly class PreparedBookFiles implements PreparedBookCacheInterface
{
    /** Storage-root child that holds the books. Video directories are UUIDs, so this name cannot collide. */
    public const string DIRECTORY = 'prepared-books';

    /** What a book on its way out is called, so that no reader finds half of one. */
    private const string LEAVING = 'leaving-';

    /** A book that is read counts as read now when its last such mark is older than this. */
    private const int MARK_SECONDS = 3600;

    /** The part of the limit that an eviction leaves filled, so that not every book causes one. */
    private const float FILLED = 0.9;

    public function __construct(
        private SystemSettingsPortInterface $settings,
        #[Autowire('%env(CONVERT_STORAGE_PATH)%')]
        private string $basePath,
    ) {
    }

    /** The folder of a book for a reader, whose reading decides how long it stays; null until it is prepared. */
    public function read(DocumentSource $source): ?string
    {
        $folder = $this->path($source);
        clearstatcache(true, $folder);
        $readAt = @filemtime($folder);
        if ($readAt === false) {
            return null;
        }
        if ($readAt < time() - self::MARK_SECONDS) {
            @touch($folder);
        }

        return $folder;
    }

    /** Moves a finished book into its place in one step. */
    public function publish(DocumentSource $source, string $prepared): void
    {
        $folder = $this->path($source);
        $parent = dirname($folder);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException(sprintf('The folder %s could not be created.', $parent));
        }
        // A book that is there was made from the same content by the same rules.
        if (!@rename($prepared, $folder) && !is_dir($folder)) {
            throw new RuntimeException('A prepared book could not be moved into the cache.');
        }
        @touch($folder);
    }

    /** Deletes the books unread for longest once all of them together pass the limit, but never the one read last. */
    public function evict(): void
    {
        foreach (glob($this->root() . '/' . self::LEAVING . '*', GLOB_ONLYDIR) ?: [] as $left) {
            WorkerOwnedTree::remove($left);
        }
        $books = $this->books();
        foreach (array_keys($books) as $folder) {
            // Prepared by the rules of another version, which nobody asks for any more.
            if (!str_ends_with($folder, self::version())) {
                $this->delete($folder);
                unset($books[$folder]);
            }
        }
        $limit = $this->limit();
        $bytes = array_sum(array_column($books, 'bytes'));
        if ($bytes <= $limit) {
            return;
        }
        uasort($books, static fn (array $one, array $other): int => $one['readAt'] <=> $other['readAt']);
        array_pop($books);
        foreach ($books as $folder => $book) {
            if ($bytes <= $limit * self::FILLED) {
                break;
            }
            $this->delete($folder);
            $bytes -= $book['bytes'];
        }
    }

    #[\Override]
    public function usage(): PreparedBookCacheUsage
    {
        return $this->sum($this->books());
    }

    #[\Override]
    public function clear(): PreparedBookCacheUsage
    {
        $books = $this->books();
        array_walk($books, fn (array $book, string $folder) => $this->delete($folder));

        return $this->sum($books);
    }

    /** @param array<string, array{readAt: int, bytes: int}> $books */
    private function sum(array $books): PreparedBookCacheUsage
    {
        return new PreparedBookCacheUsage(count($books), array_sum(array_column($books, 'bytes')), $this->limit());
    }

    private function limit(): int
    {
        return (int) $this->settings->get(TranscodeSettingDefinitions::BOOK_CACHE_GIB) * 1024 ** 3;
    }

    /** @return array<string, array{readAt: int, bytes: int}> */
    private function books(): array
    {
        clearstatcache();
        $books = [];
        foreach (glob($this->root() . '/??/*', GLOB_ONLYDIR) ?: [] as $folder) {
            // Another process can delete the book after it was listed.
            $readAt = @filemtime($folder);
            if ($readAt !== false) {
                $books[$folder] = ['readAt' => $readAt, 'bytes' => WorkerOwnedTree::fileBytes($folder)];
            }
        }

        return $books;
    }

    /** A response that sends a file holds it open and is not disturbed. */
    private function delete(string $folder): void
    {
        $leaving = $this->root() . '/' . self::LEAVING . bin2hex(random_bytes(8));
        if (@rename($folder, $leaving)) {
            WorkerOwnedTree::remove($leaving);
            @rmdir(dirname($folder));
        }
    }

    private function path(DocumentSource $source): string
    {
        return $this->root() . '/' . substr($source->key, 0, 2) . '/' . $source->key . self::version();
    }

    private static function version(): string
    {
        return '-' . PreparedBooksInterface::VERSION;
    }

    /** The resolved root: a file is served from its real path only. */
    private function root(): string
    {
        return (realpath($this->basePath) ?: rtrim($this->basePath, '/')) . '/' . self::DIRECTORY;
    }
}
