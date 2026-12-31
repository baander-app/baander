<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureCacheUsage;
use App\Transcode\Application\Port\PagePictureCacheInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One JPEG per page and width, and one file with the words of a page, below `page-pictures/` in the
 * converted-media storage. The names hold a digest over the library and the content of the file, so the
 * results of any run are interchangeable and need no record of who made them. Below, a picture stands for
 * both kinds.
 */
#[AsAlias(PagePictureCacheInterface::class)]
final readonly class PagePictureFiles implements PagePictureCacheInterface
{
    /** Storage-root child that holds the pictures. Video directories are UUIDs, so this name cannot collide. */
    public const string DIRECTORY = 'page-pictures';

    private const string SCRATCH = 'scratch';

    /** A picture that is read counts as read now when its last such mark is older than this. */
    private const int MARK_SECONDS = 3600;

    /** The part of the limit that an eviction leaves filled, so that not every batch causes one. */
    private const float FILLED = 0.9;

    public function __construct(
        private SystemSettingsPortInterface $settings,
        #[Autowire('%env(CONVERT_STORAGE_PATH)%')]
        private string $basePath,
    ) {
    }

    /** The picture for a reader, whose reading decides how long it stays; null until it is drawn. */
    public function read(PagePictureBatch $batch, int $page): ?string
    {
        $picture = $this->path($batch, $page);
        clearstatcache(true, $picture);
        $readAt = @filemtime($picture);
        if ($readAt === false) {
            return null;
        }
        if ($readAt < time() - self::MARK_SECONDS) {
            @touch($picture);
        }

        return $picture;
    }

    public function holds(PagePictureBatch $batch, int $page): bool
    {
        $picture = $this->path($batch, $page);
        clearstatcache(true, $picture);

        return is_file($picture);
    }

    /** Moves a finished picture into its place in one step. */
    public function publish(PagePictureBatch $batch, int $page, string $file): void
    {
        $picture = $this->path($batch, $page);
        self::create(dirname($picture), 0755);
        if (!@rename($file, $picture)) {
            throw new RuntimeException('A page picture could not be moved into the cache.');
        }
    }

    /**
     * An empty folder for one run. A deployment draws one batch at a time, so whatever another job
     * left behind goes.
     */
    public function scratch(string $name): string
    {
        $this->removeScratch();
        $directory = $this->root() . '/' . self::SCRATCH . '/' . $name;
        self::create($directory, 0700);

        return $directory;
    }

    /** @throws WorkerOwnedTreeRemovalException */
    public function removeScratch(): void
    {
        WorkerOwnedTree::remove($this->root() . '/' . self::SCRATCH);
    }

    /** Deletes the pictures unread for longest once all of them together pass the limit. */
    public function evict(): void
    {
        $pictures = $this->pictures();
        $usage = $this->sum($pictures);
        $bytes = $usage->bytes;
        if ($bytes <= $usage->limitBytes) {
            return;
        }
        uasort($pictures, static fn (array $one, array $other): int => $one['readAt'] <=> $other['readAt']);
        foreach ($pictures as $picture => $stat) {
            if ($bytes <= $usage->limitBytes * self::FILLED) {
                break;
            }
            self::delete($picture);
            $bytes -= $stat['bytes'];
        }
    }

    #[\Override]
    public function usage(): PagePictureCacheUsage
    {
        return $this->sum($this->pictures());
    }

    #[\Override]
    public function clear(): PagePictureCacheUsage
    {
        $pictures = $this->pictures();
        foreach (array_keys($pictures) as $picture) {
            self::delete($picture);
        }

        return $this->sum($pictures);
    }

    /** @param array<string, array{readAt: int, bytes: int}> $pictures */
    private function sum(array $pictures): PagePictureCacheUsage
    {
        return new PagePictureCacheUsage(
            pages: array_filter(array_keys($pictures), static fn (string $picture): bool => str_ends_with($picture, '.jpg')) |> count(...),
            bytes: array_column($pictures, 'bytes') |> array_sum(...),
            limitBytes: (int) $this->settings->get(TranscodeSettingDefinitions::PAGE_CACHE_GIB) * 1024 ** 3,
        );
    }

    /** @return array<string, array{readAt: int, bytes: int}> */
    private function pictures(): array
    {
        clearstatcache();
        $pictures = [];
        foreach (glob($this->root() . '/??/*/*/*') ?: [] as $picture) {
            // Another process can delete the picture after it was listed.
            $stat = @stat($picture);
            if ($stat !== false) {
                $pictures[$picture] = ['readAt' => $stat['mtime'], 'bytes' => $stat['size']];
            }
        }

        return $pictures;
    }

    /** A response that sends the picture holds it open and is not disturbed. */
    private static function delete(string $picture): void
    {
        @unlink($picture);
        // The folders of the kind and the file go with their last picture; one that is not empty stays.
        if (@rmdir(dirname($picture))) {
            @rmdir(dirname($picture, 2));
        }
    }

    private function path(PagePictureBatch $batch, int $page): string
    {
        return sprintf(
            '%s/%s/%s/%s/%d.%s',
            $this->root(),
            substr($batch->source->key, 0, 2),
            $batch->source->key,
            $batch->kind(),
            $page,
            $batch->width === null ? 'json.gz' : 'jpg',
        );
    }

    /** The resolved root: the picture is served from its real path only. */
    private function root(): string
    {
        return (realpath($this->basePath) ?: rtrim($this->basePath, '/')) . '/' . self::DIRECTORY;
    }

    private static function create(string $directory, int $mode): void
    {
        if (!is_dir($directory) && !@mkdir($directory, $mode, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('The folder %s could not be created.', $directory));
        }
    }
}
