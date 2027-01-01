<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeName;

/** Decides what an episode is: from the files beside it, then from its tags, then from its name. Of the dates that of the tags comes first. */
final readonly class EpisodeDescriber
{
    /**
     * @param EpisodeFacts $described what the files beside the episode say
     * @param EpisodeDate  $fallback  for an episode of which nothing says when it came out
     */
    public function describe(EpisodeFacts $described, AudioTags $tags, EpisodeName $name, EpisodeDate $fallback): EpisodeFacts
    {
        $date = EpisodeDate::fromText($tags->date, DateSource::Tag)
            ?? $described->date
            ?? ($name->date === null ? null : EpisodeDate::on($name->date, DateSource::Name))
            ?? EpisodeDate::ofYear($tags->date)
            ?? $fallback;

        return new EpisodeFacts(date: $date)
            ->completedFrom($described->withoutFeed($tags->feedUrl))
            ->completedFrom(self::ofTags($tags))
            ->completedFrom(new EpisodeFacts(title: $name->title, season: $name->season, number: $name->number))
            ->completedFrom(new EpisodeFacts(number: $tags->track))
            ->cut();
    }

    /** What the tags say, without their date. */
    public static function ofTags(AudioTags $tags): EpisodeFacts
    {
        $title = mb_trim($tags->title ?? '');

        return new EpisodeFacts(
            title: $title === '' || preg_match(NameReading::FILE_NAME, $title) === 1 ? null : $title,
            season: $tags->season,
            number: $tags->episode,
            description: $tags->description ?? $tags->comment ?? $tags->subtitle,
            guid: $tags->episodeId,
        )->cut();
    }
}
