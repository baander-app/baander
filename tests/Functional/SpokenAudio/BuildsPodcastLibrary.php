<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;

/** Stores podcasts as an import would, without files on disk. */
trait BuildsPodcastLibrary
{
    use BuildsAudiobookLibrary;

    private function podcastLibrary(User ...$members): Library
    {
        return $this->libraryOf(LibraryType::Podcast, ...$members);
    }

    private function podcasts(): PodcastRepositoryInterface
    {
        return static::getContainer()->get(PodcastRepositoryInterface::class);
    }

    /**
     * A show with an episode for each day, each with the day in its title and an hour long.
     *
     * @param list<string> $days
     */
    private function show(Library $library, string $title, array $days = [], ?string $author = null, bool $orderedByNumber = false): PodcastShow
    {
        $facts = new ShowFacts($title, $author, "About {$title}.", 'https://baander.app/feeds/private-key');
        $show = PodcastShow::create($library->getId(), $title, $facts);
        $show->describe($facts, new ShowFacts(), $orderedByNumber);
        $this->podcasts()->addShow($show);
        foreach ($days as $day) {
            $this->episode($show, "Of {$day}", $day);
        }

        return $show;
    }

    private function episode(
        PodcastShow $show,
        string $title,
        string $day,
        ?int $season = null,
        ?int $number = null,
        AudioCondition $condition = AudioCondition::Readable,
        bool $available = true,
        int $length = 3_600_000,
        DateSource $source = DateSource::Tag,
    ): PodcastEpisode {
        $library = static::getContainer()->get(LibraryRepositoryInterface::class)->findByUuid($show->getLibraryId());
        self::assertInstanceOf(Library::class, $library);
        $relativePath = "{$show->getFacts()->title}/{$title}.mp3";
        $path = $library->getPath()->toString() . '/' . $relativePath;
        $hash = random_bytes(8) |> bin2hex(...);
        $isReadable = $condition === AudioCondition::Readable;
        $episode = PodcastEpisode::create(
            $show->getId(),
            $library->getId(),
            $path,
            $relativePath,
            $hash,
            1000,
            new AudioFileContents($condition, audioHash: $isReadable ? $hash : null, length: $isReadable ? $length : 0),
            new EpisodeFacts($title, EpisodeDate::fromText($day, $source), $season, $number, "Notes on {$title}.", "guid {$title}"),
        );
        $this->podcasts()->addEpisode($episode);
        $this->index($library, $path, $hash, $available);

        return $episode;
    }
}
