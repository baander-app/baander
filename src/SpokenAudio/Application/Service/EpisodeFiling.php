<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\NameKey;
use App\SpokenAudio\Application\DTO\BesideEpisode;
use App\SpokenAudio\Application\DTO\FiledEpisodes;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedEpisodes;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\EpisodeDescriber;
use App\SpokenAudio\Domain\Service\ShowFolders;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use Psr\Clock\ClockInterface;

/**
 * Files the audio files of one show as its episodes. The caller holds the library's lock in an open
 * transaction. No row of an episode is deleted, because members have marks in it.
 */
final readonly class EpisodeFiling
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private FileRecognition $recognition,
        private ShowFolders $folders,
        private EpisodeDescriber $episodes,
        private ShowPlacement $placement,
        private ShowDescription $description,
        private EpisodeNews $news,
        private ClockInterface $clock,
    ) {}

    public function import(Uuid $libraryId, PreparedEpisodes $entry): FiledEpisodes
    {
        /** @var FilesAtWork<PodcastEpisode> $files */
        $files = new FilesAtWork();
        $found = $this->recognition->recognize($libraryId, $this->podcasts, $entry->files, $entry->leftPaths, $files, self::isAnotherEpisode(...));
        if ($found->unread !== []) {
            return new FiledEpisodes(unread: $found->unread);
        }
        $show = $this->placement->showFor($libraryId, $entry, $found->matches);
        if ($show === null) {
            return new FiledEpisodes();
        }

        $before = $this->news->before($show->getId());
        // Before the first change, because an episode can be the one from which another takes its former picture.
        $pictures = array_map(static fn (PodcastEpisode $twin): ?string => $twin->getEmbeddedCoverHash(), $found->twins);
        $filedAs = $formerCovers = [];
        foreach ($entry->files as $index => $prepared) {
            $known = $found->matches[$index] ?? null;
            $formerCovers[] = $known?->getCoverImageId();
            $filedAs[$index] = $this->file(
                $show->getId(),
                $libraryId,
                $prepared,
                $known,
                $found->contents[$index],
                $prepared->read !== null ? $prepared->read->coverHash : $pictures[$index] ?? null,
                $entry->beside[$prepared->file->absolutePath] ?? new BesideEpisode(),
                $files,
            );
        }
        array_map($this->podcasts->addEpisode(...), $files->added());
        array_map($this->podcasts->saveEpisode(...), $files->changed());
        $this->podcasts->copyChapters($found->copies($filedAs));
        foreach ($entry->files as $index => $prepared) {
            $this->fileChapters($filedAs[$index], $prepared);
        }
        $shows = array_values($files->formerOwners()) |> array_unique(...) |> (static fn (array $owners): array => array_diff($owners, [$show->getId()->toString()]));
        $emptied = $this->podcasts->findEmptyShows(array_values($shows));
        foreach ($emptied as $id) {
            $formerCovers[] = $this->podcasts->findShow(Uuid::fromString($id))?->getCoverImageId();
        }
        $this->podcasts->removeShows($emptied);
        $this->description->renew($show, $entry->described, $entry->folderName);
        $this->news->tell($show, $before);
        foreach (array_diff($shows, $emptied) as $id) {
            $former = $this->podcasts->findShow(Uuid::fromString($id));
            if ($former !== null) {
                $this->description->renew($former, $former->getDescribed());
            }
        }

        return new FiledEpisodes(
            [$show->getId(), ...array_map(Uuid::fromString(...), array_diff($shows, $emptied) |> array_values(...))],
            array_filter($formerCovers) |> array_values(...),
        );
    }

    /** @param FilesAtWork<PodcastEpisode> $files */
    private function file(
        Uuid $show,
        Uuid $libraryId,
        PreparedAudioFile $entry,
        ?PodcastEpisode $known,
        AudioFileContents $contents,
        ?string $coverHash,
        BesideEpisode $beside,
        FilesAtWork $files,
    ): PodcastEpisode {
        $file = $entry->file;
        $facts = $this->episodes->describe(
            $beside->facts,
            $contents->tags,
            $this->folders->episodeName($file->relativePath),
            // A copy or a tag program changes the time of the file, and the first one seen is the nearest to the truth.
            $known?->getDate()->source === DateSource::File
                ? $known->getDate()
                : EpisodeDate::fromTimestamp($file->modifiedAt, DateSource::File) ?? EpisodeDate::now($this->clock->now()),
        );
        if ($known === null) {
            $episode = PodcastEpisode::create($show, $libraryId, $file->absolutePath, $file->relativePath, $file->hash, $file->size, $contents, $facts);
            $episode->describe($facts, $beside->facts);
            $episode->carryPictures($coverHash, $beside->coverHash);
            $files->add($episode);

            return $episode;
        }
        $changes = [
            $known->moveTo($show),
            $known->relocate($file->absolutePath, $file->relativePath),
            $known->replaceContents($file->hash, $file->size, $contents),
            $known->describe($facts, $beside->facts),
            $known->carryPictures($coverHash, $beside->coverHash),
        ];
        if (in_array(true, $changes, true)) {
            $files->markChanged($known);
        }

        return $known;
    }

    /** One file at a time, because the lists of all files of a message can be more than memory holds. */
    private function fileChapters(PodcastEpisode $episode, PreparedAudioFile $entry): void
    {
        if ($entry->read !== null && $entry->read->chapters != $this->podcasts->findChapters($episode->getId())) {
            $this->podcasts->replaceChapters($episode, $entry->read->chapters);
        }
    }

    /** Whether the file at the path of a stored episode is not a new recording of it. */
    private static function isAnotherEpisode(PodcastEpisode $stored, PreparedAudioFile $entry): bool
    {
        $former = $stored->getContents()->tags;
        $tags = $entry->read->contents->tags ?? new AudioTags();

        return $former->episodeId !== null && $tags->episodeId !== null
            ? $former->episodeId !== $tags->episodeId
            : $former->title !== null && $tags->title !== null && NameKey::of($former->title) !== NameKey::of($tags->title);
    }
}
