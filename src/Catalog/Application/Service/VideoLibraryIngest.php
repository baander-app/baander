<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Dto\KnownVideoFiles;
use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Domain\Model\Video;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Throwable;

/** Imports the files of movie and TV libraries, and requests matches for what they and their sidecars name. */
final readonly class VideoLibraryIngest implements LibraryFilesIngestInterface
{
    private const int BATCH_SIZE = 50;

    public function __construct(
        private VideoFileIngest $videos,
        private MovieFileIngest $movies,
        private TvLibraryIngest $series,
        private VideoMatchRequestInterface $matches,
        private LoggerInterface $logger,
    ) {
    }

    public function imports(string $libraryType): bool
    {
        return in_array($libraryType, ['movie', 'tv_show'], true);
    }

    public function titled(Uuid $libraryId, array $files): array
    {
        return array_filter(array_column($files, null, 'absolutePath'), $this->videos->isImported(...));
    }

    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport
    {
        $failures = [];
        $imported = [];
        $ingest = $libraryType === 'tv_show' ? $this->series : $this->movies;
        $videoFiles = array_filter(
            $files,
            static fn (DiscoveredFile $file): bool => $file->isVideo() && $ingest->accepts($file),
        ) |> array_values(...);
        foreach (array_chunk($videoFiles, self::BATCH_SIZE) as $batch) {
            $result = $this->videos->importBatch(
                $libraryId,
                $batch,
                static fn (array $files): KnownVideoFiles => $ingest->prepareBatch($libraryId, $files),
                static function (DiscoveredFile $file, Video $video, KnownVideoFiles $known) use ($ingest, $libraryId): void {
                    $ingest->ingestFile($libraryId, $file, $video, $known);
                },
                $ingest->flush(...),
            );
            array_push($failures, ...$result['failures']);
            $written = $result['writtenPaths'];
            if ($written === null) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            array_push($imported, ...$written);
            $this->requestMatches($libraryId, array_filter(
                $batch,
                static fn (DiscoveredFile $file): bool => in_array($file->absolutePath, $written, true),
            ) |> array_values(...));
        }
        $this->requestMatches($libraryId, array_filter(
            $files,
            static fn (DiscoveredFile $file): bool => !$file->isVideo(),
        ) |> array_values(...));

        return new LibraryFilesImport($imported, $failures);
    }

    /** @param list<DiscoveredFile> $files */
    private function requestMatches(Uuid $libraryId, array $files): void
    {
        if ($files === []) {
            return;
        }
        try {
            $this->matches->requestAfterImport($libraryId, array_map(
                static fn (DiscoveredFile $file): string => $file->relativePath,
                $files,
            ));
        } catch (Throwable $failure) {
            $this->logger->warning('Video files were imported but their match requests could not be queued.', [
                'library_id' => $libraryId->toString(),
                'exception' => $failure,
            ]);
        }
    }
}
