<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDatePrecision;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Shared\Domain\Service\GivenName;
use InvalidArgumentException;
use Normalizer;

/**
 * Reads what the file name of a comic says: the title, then the volume and the number, then the name of the
 * story. What brackets hold is a year, a date, a number, a volume, or a remark of whoever made the file.
 *
 * A year in brackets in front of the number is the one in which the series began, as in `Sample Tales (2016) #12`,
 * and elsewhere that of the issue.
 *
 * @phpstan-type Place array{offset: int, end: int, value: string, year?: string}
 */
final readonly class ComicNameParser
{
    private const string YEAR = '(?:1[89]|20)\d\d';

    /** Nothing of a word or a number may touch what is read as one. */
    private const string START = '(?<![\p{L}\p{N}])';

    private const string END = '(?![\p{L}\p{N}])';

    /** An unclosed bracket ends with the name. */
    private const string BRACKETS = '~\((?<text>[^()]*)(?:\)|$)|\[(?<text>[^\[\]]*)(?:\]|$)|\{(?<text>[^{}]*)(?:\}|$)~uJ';

    /** Fills brackets and a volume that are read already, byte for byte, so that every place in the name stays. */
    private const string READ = "\x1F";

    private const string VOLUME = '(?:(?:volume|vol|tome|bind|band|bd)[\s.-]*|[vt]\.?)(?<value>\d{1,4}(?:\.\d)?)(?:-\d{1,4})?';

    /** Of a double number such as `#1-2` the first counts. */
    private const string SIGN = '(?:' . self::START . '(?:issue|number|nummer|nr|no)[\s.]*)?\#\s*(?<value>\d+(?=-\d)|-?[\p{L}\p{N}](?:[\p{L}\p{N}.-]*[\p{L}\p{N}])?)(?:-\d+)?';

    private const string DIGITS = '(?<value>\d{1,6}(?:\.\d{1,2})?\p{L}?)(?:-\d{1,6})?';

    /** The number of a weekly is that of its week, since no comic is ordered by weeks. */
    private const string WEEK_WORDS = 'uge|week|woche|kw|vecka|uke';

    /** Danish, Norwegian, Swedish and German names put the year in front of the number, as in `1995 nr. 35`. */
    private const string NUMBER_WORD = '(?:(?<year>' . self::YEAR . ')[\s,-]+(?=nr|nummer|h|ausgabe|' . self::WEEK_WORDS . '))?'
        . '(?:(?:issue|number|nummer|nr|no|hæfte|hefte|häfte|heft|ausgabe|' . self::WEEK_WORDS . ')[\s.]*|n[.°º]\s*)';

    /** `c2c`, from cover to cover, is a remark on a scan. */
    private const string CHAPTER_WORD = '(?!c2c)(?:(?:chapter|chap|chp|ch|kapitel|episode|ep)[\s.]*|c)';

    /** A number that is certain to be that of the issue, so that a volume in the words behind it is part of the story. */
    private const string CERTAIN = '(?<!part )(?<!del )(?<!teil )(?<value>0\d{1,5})' . self::END . '(?=\s+-\s)';

    private const string PART_WORD = '(?:part|del|teil)[\s.]*';

    /** With a zero in front, or of three digits at most: a longer one is rather a year or a part of the title. */
    private const string SHORT_NUMBER = '0\d{0,5}|\d{1,3}';

    /** A number without a word: no year, not behind an apostrophe or a hyphen, and with one letter at most. */
    private const string PLAIN = '(?<![\p{L}\p{N}.\#\'’-])(?!' . self::YEAR . self::END . ')(?<value>\d{1,6}(?:\.[1-9]\d?)?|\d{2,6}[a-d])(?:-\d{1,6}|\s*(?:of|af)\s*\d+)?';

    private const string TAGS = '(?:[\s.,\x1F-]+(?:digital|web(?:rip|-?dl)?|retail|hybrid|true|c2c|ctc|scan|scans|scanlation|noads|repaired|fixed|hd|comic|comics'
        . '|danish|dansk|english|engelsk|german|deutsch|swedish|svensk|norwegian|norsk|nordic|e-?book(?:-[\p{L}\p{N}]+)?|cb[zrt7](?:-[\p{L}\p{N}]+)?))+[\s.\x1F]*$';

    /** What follows a number that stands for the issue: nothing more, brackets, a dash, or the year. */
    private const string BOUNDARY = '(?=[\s,]*(?:$|\x1F|:|[\s-]*-\s|[\s,-]+' . self::YEAR . self::END . ')|' . self::TAGS . ')';

    public function __construct(private IssueNameParser $magazines)
    {
    }

    /**
     * A file that starts with its number takes the title from the folder it lies in. Without one, what follows the
     * number is the title, and a name of a number alone is its own title.
     *
     * @param string $relativePath below the folder of the library
     *
     * @return StatedIssue with a series, and with a volume only beside a number or for a year
     */
    public function parse(string $relativePath): StatedIssue
    {
        // A control character would pass for what is read, and the database refuses one of them.
        $path = (string) preg_replace('/\p{Cc}/u', ' ', mb_scrub($relativePath));
        $folders = explode('/', $path);
        $stem = (string) preg_replace('/(?<=.)\.cb[zrt7]$/iDs', '', array_pop($folders));
        $file = $this->read($stem);
        [$series, $volume, $year] = $file->series === null ? $this->folder($folders) : [$file->series, null, null];
        $name = $series === null ? null : $file->name;
        $series ??= $file->name;
        if ($series === null) {
            return new StatedIssue(series: GivenName::of($stem) ?? basename($path));
        }
        [$number, $volume] = $file->number === null && ($file->volume ?? 1000) < 1000
            ? [(string) $file->volume, $volume]
            : [$file->number, $file->volume ?? $volume];

        return new StatedIssue($series, $number, $volume, $name, $file->date, $file->date === null ? $file->year ?? $year : null, isChapter: $file->isChapter);
    }

    /**
     * What the folders say, the innermost first: one that is named like a volume or a year lies in that of the title.
     * When all are, the outermost is the title.
     *
     * @param list<string> $folders
     *
     * @return array{?string, ?int, ?int} the title, the volume and the year
     */
    private function folder(array $folders): array
    {
        $volume = $year = null;
        foreach (array_reverse($folders) as $name) {
            if (preg_match('/^\s*(' . self::YEAR . ')\s*$/D', $name, $match) === 1) {
                $year ??= (int) $match[1];
                continue;
            }
            $folder = $this->read($name);
            // The year beside the title of a series is that of its beginning.
            $volume ??= $folder->volume ?? $folder->year;
            if ($folder->series !== null) {
                return [$folder->series, $volume, $year];
            }
        }

        return [GivenName::of($folders[0] ?? ''), null, null];
    }

    /** What a name says by itself; the series is null where the number or the volume begins the name. */
    private function read(string $name): StatedIssue
    {
        $text = self::withSpaces($name);
        $brackets = self::brackets($text);
        $rest = array_reduce($brackets, self::without(...), $text);

        $signed = self::all(self::SIGN . self::END, $rest)[0] ?? null;
        $volume = self::first(self::VOLUME, $rest);
        if ($volume !== null && self::isInStory($volume, $signed ?? self::first(self::CERTAIN, $rest), $rest)) {
            $volume = null;
        }
        if ($volume !== null) {
            $rest = self::without($rest, $volume);
        }
        // In front of a volume, or of another number, it is part of the title: `Sample No. 8 v01`, `Sample No. 8 036`.
        $number = $signed ?? array_find(
            self::all(self::START . self::NUMBER_WORD . self::DIGITS . self::END . '(?!\s+(?:0\d+|\d{3})' . self::END . ')', $rest),
            static fn (array $place): bool => $volume === null || $place['offset'] > $volume['offset'],
        );
        $chapter = $number === null ? self::first(self::CHAPTER_WORD . self::DIGITS, $rest) : null;
        $isPlain = ($number ?? $chapter ?? $volume) === null;
        $number ??= $chapter ?? ($volume === null ? self::plain($rest) ?? self::inBrackets($brackets) : self::behind($volume, $rest));
        if ($isPlain) {
            $dated = $this->dated($rest, $number);
            if ($dated !== null) {
                return $dated;
            }
        }

        $place = $number ?? $volume;
        [$before, $after] = $place === null ? [$rest, ''] : [substr($rest, 0, $place['offset']), substr($rest, $place['end'])];
        [$date, $year, $began] = $this->dates($brackets, $number['offset'] ?? 0);
        $year ??= isset($number['year']) ? (int) $number['year'] : null;
        [$story, $yearBehind] = self::story($after);
        [$title, $yearOfTitle] = $place === null ? self::titleAndYear($before) : [self::words($before), null];

        // `v03.5` is no volume that a title could have.
        $half = $volume !== null && str_contains($volume['value'], '.') ? $volume['value'] : null;

        return new StatedIssue(
            series: $title === '' ? null : $title,
            number: $number['value'] ?? $half,
            // A chapter counts on through the volumes that collect it.
            volume: match (true) {
                $chapter !== null, $half !== null => null,
                $volume !== null => (int) $volume['value'],
                default => $began,
            },
            name: $story === '' ? null : $story,
            date: $date,
            year: $year ?? $yearBehind ?? $yearOfTitle,
            isChapter: $chapter !== null,
        );
    }

    /**
     * A name that ends with a date outside of brackets, as those of magazines do. A number that was found is its day
     * or its month when the date begins no later.
     *
     * @param Place|null $number
     */
    private function dated(string $text, ?array $number): ?StatedIssue
    {
        $parsed = strtr($text, [self::READ => ' ']) |> $this->magazines->parse(...);
        $title = self::words($parsed->title);
        $date = $parsed->designation->date;
        $before = $number === null ? '' : substr($text, 0, $number['offset']) |> self::words(...);
        $isDay = $number !== null && $date?->precision === IssueDatePrecision::Day && strlen($title) <= strlen($before);

        return $date !== null && $title !== '' && ($number === null || $isDay) ? new StatedIssue(series: $title, date: $date) : null;
    }

    /**
     * `Sample Tales (001)`, for a name without any other number.
     *
     * @param list<Place> $brackets
     *
     * @return Place|null
     */
    private static function inBrackets(array $brackets): ?array
    {
        return array_find($brackets, static fn (array $bracket): bool => preg_match('/^(?:' . self::SHORT_NUMBER . ')$/D', $bracket['value']) === 1);
    }

    /** The name in composed form, with spaces for the signs that stand for them. */
    private static function withSpaces(string $name): string
    {
        $text = strtr((string) Normalizer::normalize($name), ['_' => ' ', '–' => '-', '—' => '-']) |> trim(...);
        if (preg_match('/\s/', $text) !== 1) {
            $text = (string) preg_replace('/(?<!\d)\.|\.(?!\d(?!\d))/', ' ', $text);
        }
        if (preg_match('/\s/', trim($text)) !== 1) {
            $text = (string) preg_replace('/(?<![\d#])-|-(?!\d)/', ' ', $text);
        }

        // A date is read in brackets, and a number or a volume without them.
        return (string) preg_replace(
            [
                '/(?<![\d(\[{])(' . self::YEAR . '-\d\d-\d\d)(?!\d)/',
                '/[(\[{]\s*(\d+)\s*(?:of|af)\s*\d+\s*[)\]}]/iu',
                '/[(\[{]\s*(\#\s*[\d½¼¾][\p{L}\p{N}.-]*|(?:v|vol\.?\s*|volume\s*|c|ch\.?\s*)\d+)\s*[)\]}]/iu',
            ],
            ['($1)', '#$1', '$1'],
            $text,
        );
    }

    /** @return list<Place> */
    private static function brackets(string $text): array
    {
        preg_match_all(self::BRACKETS, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $match): array => [
            'offset' => $match[0][1],
            'end' => $match[0][1] + strlen($match[0][0]),
            'value' => trim($match['text'][0]),
        ], $matches);
    }

    /** @param Place $place */
    private static function without(string $text, array $place): string
    {
        return substr_replace($text, str_repeat(self::READ, $place['end'] - $place['offset']), $place['offset'], $place['end'] - $place['offset']);
    }

    /**
     * @param Place      $volume
     * @param Place|null $number
     */
    private static function isInStory(array $volume, ?array $number, string $text): bool
    {
        return $number !== null && $volume['offset'] > $number['end']
            && preg_match('/\p{L}/u', substr($text, $number['end'], $volume['offset'] - $number['end'])) === 1;
    }

    /** @return Place|null */
    private static function first(string $pattern, string $text): ?array
    {
        return self::all(self::START . $pattern . self::END, $text)[0] ?? null;
    }

    /** @return list<Place> */
    private static function all(string $pattern, string $text): array
    {
        preg_match_all('~' . $pattern . '~iu', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        return array_map(static fn (array $match): array => [
            'offset' => $match[0][1],
            'end' => $match[0][1] + strlen((string) $match[0][0]),
            'value' => (string) $match['value'][0],
            ...isset($match['year'][0]) ? ['year' => $match['year'][0]] : [],
        ], $matches);
    }

    /**
     * The number that no word announces. A title can hold numbers of its own, as in `Sample 99 - Tales 04`, so one
     * with a zero in front goes first, and one inside the name counts only with such a zero.
     *
     * @return Place|null
     */
    private static function plain(string $text): ?array
    {
        // `2019-35`, `35-2019`
        $ofYear = self::first('(?<year>' . self::YEAR . ')-(?<value>\d{1,3})', $text) ?? self::first('(?<value>\d{1,3})-(?<year>' . self::YEAR . ')', $text);
        if ($ofYear !== null) {
            return $ofYear;
        }
        $leading = self::all('^\s*(?<value>' . self::SHORT_NUMBER . ')(?:\s*(?:of|af)\s*\d+)?(?=[\s,]*(?:$|\x1F|-\s|\.\s))', $text)[0] ?? null;
        if ($leading !== null) {
            return $leading;
        }
        $part = self::first(self::PART_WORD . self::DIGITS, $text);
        $isPart = static fn (array $place): bool => $place['end'] === ($part['end'] ?? null);
        $isInside = static fn (array $place): bool => preg_match('/\p{L}/u', substr($text, 0, $place['offset'])) === 1 && !$isPart($place);
        $isPadded = static fn (array $place): bool => str_starts_with($place['value'], '0') && !$isPart($place);
        $ending = array_filter(self::all(self::PLAIN . self::END . self::BOUNDARY, $text), $isInside);
        $all = self::all(self::PLAIN . self::END, $text);

        return array_find($ending, $isPadded)
            ?? array_first($ending)
            ?? array_find($all, static fn (array $place): bool => $isPadded($place) && $isInside($place))
            ?? array_find($all, $isPadded)
            ?? $part;
    }

    /**
     * The number directly behind a volume, as in `v2 012`.
     *
     * @param Place $volume
     *
     * @return Place|null
     */
    private static function behind(array $volume, string $text): ?array
    {
        return array_find(
            self::all(self::PLAIN . self::END . self::BOUNDARY, $text),
            static fn (array $place): bool => $place['offset'] > $volume['offset']
                && trim(substr($text, $volume['end'], $place['offset'] - $volume['end']), ' ,-') === '',
        );
    }

    /**
     * @param list<Place> $brackets
     *
     * @return array{?IssueDate, ?int, ?int} the date and the year of the issue, and the year in which its series began
     */
    private function dates(array $brackets, int $number): array
    {
        $date = $year = $began = null;
        foreach ($brackets as ['offset' => $offset, 'value' => $text]) {
            if (preg_match('/^(' . self::YEAR . ')(?:\s*-\s*' . self::YEAR . ')?$/D', $text, $match) !== 1) {
                $date ??= $this->date($text);
            } elseif ($offset < $number) {
                $began ??= (int) $match[1];
            } else {
                $year ??= (int) $match[1];
            }
        }

        return [$date, $year, $began];
    }

    private function date(string $text): ?IssueDate
    {
        if (preg_match('/^(' . self::YEAR . ')-(\d\d)$/D', $text, $match) === 1) {
            try {
                return IssueDate::month((int) $match[1], (int) $match[2]);
            } catch (InvalidArgumentException) {
                return null;
            }
        }
        // The names of magazines hold every form of a date, behind a title.
        $parsed = $this->magazines->parse('x ' . $text);

        return $parsed->title === 'x' ? $parsed->designation->date : null;
    }

    /** @return array{string, ?int} the name of the story, and a year that stands between it and the number */
    private static function story(string $text): array
    {
        $text = (string) preg_replace('~' . self::TAGS . '~iu', '', $text);
        if (preg_match('/^[\s,-]*(' . self::YEAR . ')' . self::END . '(.*)$/Dsu', $text, $match) === 1) {
            $behind = self::words($match[2]);
            if ($behind === '' || preg_match('/^\s+\d/', $text) === 1) {
                return [$behind, (int) $match[1]];
            }
        }

        return [self::words($text), null];
    }

    /** @return array{string, ?int} for a name without a number, whose last year can be a part of its title */
    private static function titleAndYear(string $text): array
    {
        $hasYear = preg_match('~^(?<title>.+?\bannual)[\s,-]+(?<year>' . self::YEAR . ')[\s\x1F]*$~Diu', $text, $match) === 1
            || preg_match('~^(?<title>.*?\p{L}.*?)[\s,-]+(?<year>' . self::YEAR . ')' . self::TAGS . '~iu', $text, $match) === 1;

        return $hasYear ? [self::words($match['title']), (int) $match['year']] : [self::words($text), null];
    }

    private static function words(string $text): string
    {
        // Where a volume was taken out, the dashes around it meet.
        $words = (string) preg_replace(['/[\s\x1F]+/u', '/(?: -){2,} /'], [' ', ' - '], $text);

        return mb_trim($words, ' ,;:-')
            |> (static fn (string $words): string => mb_ltrim($words, ' .'))
            |> (static fn (string $words): string => GivenName::of($words) ?? '');
    }
}
