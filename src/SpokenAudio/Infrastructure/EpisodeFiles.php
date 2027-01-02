<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use FilesystemIterator;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(EpisodeFilesInterface::class)]
final readonly class EpisodeFiles implements EpisodeFilesInterface
{
    private const string PART = 'part';

    /** Beside the folders of the libraries, because one turn runs at a time for all of them. */
    private const string LOCK = '.turn';

    private const int OLD_SECONDS = 86400;

    public function __construct(
        private KeptLibraryFilesInterface $libraries,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function partOf(Uuid $library, PublicId $episode): string
    {
        return $this->path($library, $episode, self::PART);
    }

    #[\Override]
    public function drop(Uuid $library, array $episodes): void
    {
        $folder = $this->libraries->folder($library);
        if ($folder === null) {
            return;
        }
        // By their possible names, because the folder holds the files of all episodes of the library.
        $extensions = [self::PART, ...array_merge(...array_map(static fn (MediaContainer $container): array => $container->extensions(), MediaContainer::cases()))];
        foreach ($episodes as $episode) {
            foreach ($extensions as $extension) {
                $path = "{$folder}/{$episode}.{$extension}";
                if (is_file($path) && !is_link($path)) {
                    @unlink($path);
                }
            }
        }
    }

    #[\Override]
    public function alone(Uuid $library, callable $turn): mixed
    {
        $folder = $this->folder($library);
        // It is missing after a restore of the database alone.
        if (!is_dir($folder)) {
            @mkdir($folder, 0755, true);
        }
        // The system gives the lock back when a worker dies.
        $lock = @fopen(dirname($folder) . '/' . self::LOCK, 'c') ?: throw new RuntimeException('The storage of episodes cannot be written.');
        try {
            return flock($lock, LOCK_EX | LOCK_NB) ? $turn() : null;
        } finally {
            fclose($lock);
        }
    }

    #[\Override]
    public function keep(Uuid $library, PublicId $episode, MediaContainer $container): DiscoveredFile
    {
        $path = $this->path($library, $episode, $container->extensions()[0]);
        if (!@rename($this->partOf($library, $episode), $path)) {
            throw new RuntimeException('The file of an episode could not be given its name.');
        }

        return self::discover($path) ?? throw new RuntimeException('The file of an episode cannot be read.');
    }

    #[\Override]
    public function find(Uuid $library, PublicId $episode): ?DiscoveredFile
    {
        $found = array_find(
            $this->files($library),
            static fn (SplFileInfo $file): bool => $file->getExtension() !== self::PART && self::episodeOf($file) === $episode->toString(),
        );

        return $found === null ? null : self::discover($found->getPathname());
    }

    #[\Override]
    public function isThere(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path);
    }

    #[\Override]
    public function remove(Uuid $library, string ...$paths): void
    {
        $folder = $this->folder($library);
        foreach ($paths as $path) {
            if (dirname($path) === $folder) {
                @unlink($path);
            }
        }
    }

    #[\Override]
    public function old(Uuid $library): array
    {
        $before = $this->clock->now()->getTimestamp() - self::OLD_SECONDS;
        $old = [];
        foreach ($this->files($library) as $file) {
            $changed = @filemtime($file->getPathname());
            if ($changed !== false && $changed < $before) {
                $old[self::episodeOf($file)][] = $file->getPathname();
            }
        }

        return $old;
    }

    #[\Override]
    public function freeBytes(Uuid $library): ?int
    {
        $free = @disk_free_space($this->folder($library));

        return $free === false ? null : (int) $free;
    }

    private static function discover(string $path): ?DiscoveredFile
    {
        clearstatcache(true, $path);
        $file = OpenedFile::at($path);
        $hash = $file?->hash('xxh3');

        return $file === null || $hash === null
            ? null
            : new DiscoveredFile($path, basename($path), pathinfo($path, PATHINFO_EXTENSION), $file->size, $file->modifiedAt, $hash);
    }

    private static function episodeOf(SplFileInfo $file): string
    {
        return $file->getBasename(".{$file->getExtension()}");
    }

    /** @return list<SplFileInfo> */
    private function files(Uuid $library): array
    {
        $folder = $this->folder($library);

        return is_dir($folder)
            ? array_filter(
                iterator_to_array(new FilesystemIterator($folder), false),
                static fn (SplFileInfo $file): bool => $file->isFile() && !$file->isLink() && preg_match(PublicId::REGEX, self::episodeOf($file)) === 1,
            ) |> array_values(...)
            : [];
    }

    private function path(Uuid $library, PublicId $episode, string $extension): string
    {
        return "{$this->folder($library)}/{$episode->toString()}.{$extension}";
    }

    private function folder(Uuid $library): string
    {
        return $this->libraries->folder($library) ?? throw new RuntimeException('The library does not exist, or the server does not keep its files.');
    }
}
