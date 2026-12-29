<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\GroupedEpisode;
use App\SpokenAudio\Domain\ValueObject\GroupedShow;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/** Makes one show of each folder. Subfolders that are named as a season, a number or a year are its seasons. */
final readonly class ShowGrouping
{
    private const string SEASON_FOLDER = '~^(?:(?:' . NameReading::SEASON . ')[\s.#-]*(?<number>\d{1,4})|(?<number>\d{1,4})[\s.]*(?:' . NameReading::SEASON . '))'
        . '(?=$|\s*[-–—:,.(\[])~iuDJ';

    private const string NUMBERED_FOLDER = '~^\d{1,4}$~D';

    public function __construct(private EpisodeNameParser $nameParser = new EpisodeNameParser()) {}

    /**
     * @param list<SpokenAudioFile> $files
     *
     * @return list<GroupedShow> in the order of their folders
     */
    public function group(array $files): array
    {
        $episodes = [];
        foreach ($files as $file) {
            $folder = $file->folder();
            $season = null;
            while (($number = self::seasonOf($folder)) !== null) {
                $season ??= $number;
                $folder = SpokenAudioFile::folderAbove($folder);
            }

            $name = $this->nameParser->parse($file->stem(), self::title($folder))->inSeason($season);
            $episodes[$folder][] = new GroupedEpisode($file, $name);
        }

        $shows = [];
        foreach ($episodes as $folder => $episodesOfShow) {
            $shows[] = new GroupedShow((string) $folder, self::title((string) $folder), self::oldestFirst($episodesOfShow));
        }
        $keys = array_map(static fn (GroupedShow $show): string => NameReading::sortKey("{$show->folder}/"), $shows);
        array_multisort($keys, SORT_STRING, $shows);

        return $shows;
    }

    private static function title(string $folder): ?string
    {
        return $folder !== '' ? NameReading::lastFolder($folder) : null;
    }

    private static function seasonOf(string $folder): ?int
    {
        $name = NameReading::lastFolder($folder);
        if (preg_match(self::SEASON_FOLDER, $name, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            return (int) $match['number'];
        }

        // Directly below the library's folder a number is the name of a show.
        return SpokenAudioFile::folderAbove($folder) !== '' && preg_match(self::NUMBERED_FOLDER, $name) === 1 ? (int) $name : null;
    }

    /**
     * By date when every episode has one, otherwise by season and number.
     *
     * @param non-empty-list<GroupedEpisode> $episodes
     *
     * @return non-empty-list<GroupedEpisode>
     */
    private static function oldestFirst(array $episodes): array
    {
        $dates = array_map(self::date(...), $episodes);
        $everyEpisodeHasADate = !in_array('', $dates, true);

        $keys = [];
        foreach ($episodes as $index => $episode) {
            $number = sprintf('%05d %05d', $episode->name->season ?? 0, $episode->name->number ?? 0);
            $order = $everyEpisodeHasADate ? "{$dates[$index]} {$number}" : "{$number} {$dates[$index]}";
            $keys[] = "{$order}\0" . NameReading::sortKey($episode->file->path);
        }
        array_multisort($keys, SORT_STRING, $episodes);

        return $episodes;
    }

    /** The tag's date when it states a day, otherwise that of the name; empty without one. */
    private static function date(GroupedEpisode $episode): string
    {
        return preg_match('/^\d{4}-\d\d-\d\d(?!\d)/', $episode->file->date ?? '', $match) === 1
            ? $match[0]
            : $episode->name->date?->format('Y-m-d') ?? '';
    }
}
