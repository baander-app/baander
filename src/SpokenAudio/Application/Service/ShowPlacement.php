<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedEpisodes;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\ShowDescriber;
use App\SpokenAudio\Domain\Service\ShowFolders;
use App\SpokenAudio\Domain\ValueObject\ShowSurvey;

/**
 * Finds the show of a folder, whose row holds the corrections and what members chose. A message brings a
 * part of a folder, which can be new files alone. The scan indexes every file before it publishes the
 * first message, so the file index tells where the episodes of each show are now.
 */
final readonly class ShowPlacement
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private LibraryMediaFilesInterface $mediaFiles,
        private ShowDescriber $describer,
    ) {}

    /**
     * Records which episodes left their paths, for each show that the folder can belong to. The scan does so
     * itself only after it published the messages. Runs before the transaction that files the message.
     *
     * @param list<PreparedAudioFile> $files
     */
    public function recordWhatLeft(Uuid $libraryId, PreparedEpisodes $entry, array $files): void
    {
        $holder = $this->podcasts->findShowInFolder($libraryId, $entry->folder);
        if ($files === [] || ($holder !== null && $this->isInPlace($libraryId, $holder->getId()->toString()))) {
            return;
        }
        $known = $this->podcasts->findFilesLike(
            $libraryId,
            [],
            array_map(static fn (PreparedAudioFile $file): string => $file->file->hash, $files),
            PreparedAudioFile::audioHashes($files),
        );
        $owners = array_map(static fn (PodcastEpisode $episode): string => $episode->getShowId()->toString(), $known);
        foreach (array_unique([...$owners, ...$this->podcasts->findShowsBelow($libraryId, $entry->path())]) as $show) {
            $this->isInPlace($libraryId, $show);
        }
    }

    /**
     * The show of the folder. It keeps the folder while one of its episodes is there. Otherwise the one takes
     * it whose episodes were moved there, because a folder was renamed.
     *
     * @param array<int, PodcastEpisode> $matches the stored episodes that the message brings
     *
     * @return ?PodcastShow null for a folder without episodes
     */
    public function showFor(Uuid $libraryId, PreparedEpisodes $entry, array $matches): ?PodcastShow
    {
        $holder = $this->podcasts->findShowInFolder($libraryId, $entry->folder);
        $holderId = $holder?->getId()->toString();
        $brought = array_map(static fn (PodcastEpisode $episode): string => $episode->getShowId()->toString(), $matches) |> array_count_values(...);
        if ($entry->files === [] || ($holderId !== null && (isset($brought[$holderId]) || $this->podcasts->findPathsInPlace($holderId) !== []))) {
            return $holder;
        }

        $candidates = array_unique([...array_keys($brought), ...$this->podcasts->findShowsBelow($libraryId, $entry->path())])
            |> (fn (array $ids): array => array_filter($ids, fn (string $id): bool => $this->podcasts->findPathsInPlace($id) === []));
        $folders = $this->foldersOf([...$candidates, ...($holderId === null ? [] : [$holderId])], $entry->root);
        // Tags that changed too leave no digest in the index; the audio of the message then tells where the show is.
        $moved = array_filter($candidates, static fn (string $id): bool => ($folders[$id][0] ?? $entry->folder) === $entry->folder);
        $counts = array_map(static fn (string $id): int => max($folders[$id][1] ?? 0, $brought[$id] ?? 0), $moved);
        array_multisort($counts, SORT_DESC, $moved);

        $show = $moved === [] ? null : $this->podcasts->findShow(Uuid::fromString($moved[0]));
        // A show whose episodes are in another folder waits for the message of that one.
        if ($holder !== null && ($show !== null || isset($folders[$holderId]))) {
            $holder->moveTo(null);
            $this->podcasts->saveShow($holder);
            $holder = null;
        }
        if ($show !== null) {
            $show->moveTo($entry->folder);
            $this->podcasts->saveShow($show);
        } elseif ($holder === null) {
            $show = PodcastShow::create($libraryId, $entry->folder, $this->describer->describe($entry->described, new ShowSurvey(), $entry->folderName));
            $this->podcasts->addShow($show);
        }

        return $show ?? $holder;
    }

    /** Whether an episode is still in the folder of its show. Records the absence of those that are not when the first one is gone. */
    private function isInPlace(Uuid $libraryId, string $show): bool
    {
        $paths = $this->podcasts->findPathsInPlace($show);
        // One that is there says that the folder was not renamed, and a show can have thousands.
        if ($paths === [] || $this->mediaFiles->markMissingUnavailable($libraryId, [$paths[0]]) === []) {
            return $paths !== [];
        }
        $gone = array_filter($this->mediaFiles->markMissingUnavailable($libraryId, $paths), is_null(...));

        return count($gone) < count($paths);
    }

    /**
     * Where most episodes of each show are now.
     *
     * @param list<string> $shows
     *
     * @return array<string, array{string, int}> the folder of a show, and how many are in it, without shows of which none was found
     */
    private function foldersOf(array $shows, string $root): array
    {
        $counts = $folders = [];
        foreach ($this->podcasts->findDirectories($shows, $root) as [$show, $directory, $episodes]) {
            $folder = ShowFolders::showFolder($directory);
            $counts[$show][$folder] = ($counts[$show][$folder] ?? 0) + $episodes;
        }
        foreach ($counts as $show => $byFolder) {
            ksort($byFolder, SORT_STRING);
            $folder = array_search(max($byFolder), $byFolder, true);
            $folders[$show] = [(string) $folder, max($byFolder)];
        }

        return $folders;
    }
}
