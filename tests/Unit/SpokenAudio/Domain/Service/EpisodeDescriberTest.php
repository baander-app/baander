<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\EpisodeDescriber;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeName;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EpisodeDescriberTest extends TestCase
{
    /** The full date of the tag, then that of a sidecar, of the name, the year of the tag, and last the time of the file. */
    #[TestWith(['2026-03-01', '2026-03-02', '2026-03-03', '2026-03-01', DateSource::Tag])]
    #[TestWith(['Sun, 01 Mar 2026 06:00:00 GMT', '2026-03-02', '2026-03-03', '2026-03-01', DateSource::Tag])]
    #[TestWith(['Sun, 01 Mar 2026 06:00 GMT', null, null, '2026-03-01', DateSource::Tag])]
    #[TestWith(['1 Mar 2026 06:00 +0200', null, null, '2026-03-01', DateSource::Tag])]
    #[TestWith(['2026-03-01T06:00Z', null, null, '2026-03-01', DateSource::Tag])]
    #[TestWith(['2026-03-01T06', null, null, '2026-03-01', DateSource::Tag])]
    #[TestWith(['2026', '2026-03-02', '2026-03-03', '2026-03-02', DateSource::Sidecar])]
    #[TestWith(['2026', null, '2026-03-03', '2026-03-03', DateSource::Name])]
    #[TestWith(['2026', null, null, '2026-01-01', DateSource::Year])]
    #[TestWith([null, null, null, '2026-12-28', DateSource::File])]
    #[TestWith(['0000', null, null, '2026-12-28', DateSource::File])]
    public function testTheBestDateIsTaken(?string $tag, ?string $sidecar, ?string $name, string $day, DateSource $source): void
    {
        $date = self::describe(
            new EpisodeFacts(date: EpisodeDate::fromText($sidecar, DateSource::Sidecar)),
            new AudioTags(date: $tag),
            new EpisodeName('The Old Pier', $name === null ? null : new DateTimeImmutable($name . 'T00:00:00Z')),
        )->date;

        self::assertSame([$day, $source], [$date?->day, $date?->source]);
    }

    public function testTheFilesBesideAnEpisodeComeBeforeItsTagsAndItsName(): void
    {
        $name = new EpisodeName('Of the name', season: 3, number: 3);
        $tags = new AudioTags(title: 'Of the tag', track: 9, description: 'Of the tag', season: 2, episode: 2, episodeId: 'tag');

        self::assertSame(
            ['Beside', 1, 2, 'Of the tag', 'tag'],
            self::said(self::describe(new EpisodeFacts('Beside', season: 1), $tags, $name)),
        );
        self::assertSame(['Of the name', 3, 3, 'Notes', null], self::said(self::describe(new EpisodeFacts(), new AudioTags(track: 9, comment: 'Notes'), $name)));
        self::assertSame(['Of the name', null, 9, null, null], self::said(self::describe(new EpisodeFacts(), new AudioTags(track: 9), new EpisodeName('Of the name'))));
    }

    /** Some programs write the name of the file into the title. */
    #[TestWith(['harbour_talk_012'])]
    #[TestWith([' '])]
    public function testATitleThatSaysNothingGivesWayToTheName(string $title): void
    {
        self::assertSame('The Old Pier', self::describe(new EpisodeFacts(), new AudioTags(title: $title), new EpisodeName('The Old Pier'))->title);
    }

    public function testImpossibleNumbersAreLeftOutAndTextsAreCut(): void
    {
        $facts = self::describe(new EpisodeFacts(), new AudioTags(title: str_repeat('ø', 600), description: str_repeat('ø', 30_000), season: -1, episode: PHP_INT_MAX), new EpisodeName('x'));

        self::assertSame([500, 20_000, null, null], [mb_strlen((string) $facts->title), mb_strlen((string) $facts->description), $facts->season, $facts->number]);
    }

    private static function describe(EpisodeFacts $beside, AudioTags $tags, EpisodeName $name): EpisodeFacts
    {
        return new EpisodeDescriber()->describe($beside, $tags, $name, EpisodeDate::now(new DateTimeImmutable('2026-12-28T12:00:00Z')));
    }

    /** @return list<int|string|null> */
    private static function said(EpisodeFacts $facts): array
    {
        return [$facts->title, $facts->season, $facts->number, $facts->description, $facts->guid];
    }
}
