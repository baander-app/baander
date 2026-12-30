<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledEpisodes;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedEpisodes;
use App\SpokenAudio\Application\Port\PodcastSidecarsInterface;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\NameReading;
use App\SpokenAudio\Domain\Service\ShowFolders;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/** Imports the files of a podcast library. The files are read first, then filed, and the covers follow, as for audiobooks. */
final readonly class PodcastIngest implements LibraryFilesIngestInterface
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private AudioPreparation $preparation,
        private PodcastSidecarsInterface $sidecars,
        private EpisodeFiling $filing,
        private PodcastCovers $covers,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
    ) {}

    #[\Override]
    public function imports(string $libraryType): bool
    {
        return $libraryType === LibraryType::Podcast->value;
    }

    #[\Override]
    public function titled(Uuid $libraryId, array $files): array
    {
        return AudioPreparation::titled($libraryId, $this->podcasts, $files);
    }

    #[\Override]
    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport
    {
        $ofShows = $failures = $imported = [];
        foreach ($files as $file) {
            $ofShows[SpokenAudioFile::folderAbove($file->relativePath) |> ShowFolders::showFolder(...)][] = $file;
        }
        foreach ($ofShows as $folder => $filesOfShow) {
            if (!$this->importShow($libraryId, (string) $folder, $filesOfShow, $failures)) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            array_push($imported, ...array_diff(array_column($filesOfShow, 'absolutePath'), array_column($failures, 'path')));
        }

        return new LibraryFilesImport($imported, $failures);
    }

    /**
     * @param non-empty-list<DiscoveredFile>           $files
     * @param list<array{path: string, error: string}> $failures gets the files that could not be read
     *
     * @return bool false when a delete with files holds the library
     */
    private function importShow(Uuid $libraryId, string $folder, array $files, array &$failures): bool
    {
        $root = substr($files[0]->absolutePath, 0, -strlen($files[0]->relativePath) - 1);
        $showFolder = rtrim("{$root}/{$folder}", '/');
        $entry = new PreparedEpisodes($folder, NameReading::lastFolder($showFolder), $this->sidecars->describeShow($libraryId, $showFolder));
        // The scan's own observation of a file is newer than the stored one.
        $audio = [
            ...$this->storedEpisodesBeside($libraryId, $folder, $files),
            ...array_column(array_filter($files, static fn (DiscoveredFile $file): bool => $file->isAudio()), null, 'absolutePath'),
        ] |> array_values(...);
        $known = $this->preparation->hashesOfReadableFiles($libraryId, $this->podcasts, $audio);
        $portions = $this->preparation->portions(
            $libraryId,
            $audio,
            static fn (DiscoveredFile $file): bool => !isset($known[$file->hash]),
            static fn (): null => null,
            $failures,
        );
        $hasAudio = false;
        foreach ($portions as $prepared) {
            $hasAudio = true;
            if (!$this->filePortion($libraryId, $root, $entry, $prepared)) {
                return false;
            }
        }

        // What lies in the folder describes the show also when the message brings nothing else.
        return $hasAudio || $this->filePortion($libraryId, $root, $entry, []);
    }

    /** @param list<PreparedAudioFile> $prepared */
    private function filePortion(Uuid $libraryId, string $root, PreparedEpisodes $entry, array $prepared): bool
    {
        $paths = array_map(static fn (PreparedAudioFile $file): string => $file->file->absolutePath, $prepared);
        $entry = $this->sidecars->besideEpisodes($libraryId, $paths) |> $entry->beside(...);
        $filed = $this->file($libraryId, $entry, $prepared);
        if ($filed->unread !== []) {
            // Another import gave the stored episodes other contents whose contents these were to take.
            $prepared = array_map(
                fn (PreparedAudioFile $file): PreparedAudioFile => $file->read === null ? $this->preparation->read($libraryId, $file->file, null) : $file,
                $prepared,
            );
            $filed = $this->file($libraryId, $entry, $prepared);
        }
        if ($filed->held) {
            return false;
        }
        // First, because only this attempt knows them: a cover that cannot be read makes the import start again.
        $this->covers->removeUnused(...$filed->formerCovers);
        foreach ($filed->shows as $show) {
            $this->covers->refresh($root, $show);
        }

        return true;
    }

    /** @param list<PreparedAudioFile> $prepared */
    private function file(Uuid $libraryId, PreparedEpisodes $entry, array $prepared): FiledEpisodes
    {
        $leftPaths = $this->preparation->leftPaths($libraryId, $this->podcasts, $prepared);
        $this->recordWhatLeft($libraryId, $entry->folder, $prepared);

        return $this->transaction->run(function () use ($libraryId, $entry, $prepared, $leftPaths): FiledEpisodes {
            if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                return new FiledEpisodes(held: true);
            }
            $this->podcasts->lockLibrary($libraryId);
            $hashes = $this->mediaFiles->lockAvailableHashesByPathsForImport(
                $libraryId,
                array_map(static fn (PreparedAudioFile $file): string => $file->file->absolutePath, $prepared),
            );
            // A file that changed since the scan saw it is published again by the next one.
            $current = array_filter($prepared, static fn (PreparedAudioFile $file): bool => ($hashes[$file->file->absolutePath] ?? null) === $file->file->hash)
                |> array_values(...);
            if ($prepared !== [] && $current === []) {
                return new FiledEpisodes();
            }

            return $this->filing->import($libraryId, $entry->of($current, $leftPaths));
        });
    }

    /**
     * Whether a folder was renamed shows in all of its episodes, of which a message brings a part. The scan
     * records the absence of the others after it published the messages.
     *
     * @param list<PreparedAudioFile> $prepared
     */
    private function recordWhatLeft(Uuid $libraryId, string $folder, array $prepared): void
    {
        $known = $this->podcasts->findFilesLike(
            $libraryId,
            [],
            array_map(static fn (PreparedAudioFile $file): string => $file->file->hash, $prepared),
            PreparedAudioFile::audioHashes($prepared),
        );
        $owners = array_map(static fn (PodcastEpisode $episode): string => $episode->getShowId()->toString(), $known) |> array_unique(...);
        $holder = $this->podcasts->findShowInFolder($libraryId, $folder)?->getId()->toString();
        if (array_diff($owners, [$holder]) !== []) {
            $this->mediaFiles->markMissingUnavailable($libraryId, $this->podcasts->findPathsOfShows([...$owners, ...($holder === null ? [] : [$holder])]));
        }
    }

    /**
     * The stored episodes to which files of the message belong that are no audio.
     *
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, DiscoveredFile> by path
     */
    private function storedEpisodesBeside(Uuid $libraryId, string $folder, array $files): array
    {
        $names = array_map(
            static fn (DiscoveredFile $file): string => (string) preg_replace('~(?:\.info\.json|\.[^./]+)$~iD', '', $file->relativePath),
            array_filter($files, static fn (DiscoveredFile $file): bool => !$file->isAudio()),
        ) |> array_unique(...) |> array_values(...);
        $show = $names === [] ? null : $this->podcasts->findShowInFolder($libraryId, $folder);
        $beside = [];
        foreach ($show === null ? [] : $this->podcasts->findEpisodesNamed($show->getId(), $names) as $episode) {
            $path = (string) $episode->getPath();
            $beside[$path] = new DiscoveredFile($path, $episode->getRelativePath(), pathinfo($path, PATHINFO_EXTENSION), $episode->getState()->size, (int) @filemtime($path), $episode->getHash());
        }

        return $beside;
    }
}
