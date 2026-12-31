<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Domain\Service\GivenName;
use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\StatedIssue;
use InvalidArgumentException;
use XMLReader;

/**
 * Reads what a `ComicInfo.xml` says of the issue. Tagging programs write `-1` for a number that they do not know.
 * The bytes come from an untrusted archive, so a text that is damaged, large or declares a document type says nothing.
 *
 * @see https://github.com/anansi-project/comicinfo
 */
final readonly class ComicInfoReader
{
    private const int MAX_BYTES = 1024 ** 2;

    /** In characters, as long as an administrator can name an issue. */
    private const int MAX_TEXT = 500;

    private const int MAX_NUMBER = 32;

    private const array FIELDS = ['Series', 'Number', 'Volume', 'Title', 'Year', 'Month', 'Day', 'Manga'];

    /** @return StatedIssue|null null when it says nothing about the issue */
    public function read(string $xml): ?StatedIssue
    {
        $fields = strlen($xml) > self::MAX_BYTES ? [] : self::fields($xml);
        $year = self::number($fields['Year'] ?? null, 1000, 9999);
        $date = $year === null ? null : self::date($year, self::number($fields['Month'] ?? null, 1, 12), self::number($fields['Day'] ?? null, 1, 31));
        // A volume of manga collects chapters, whose numbers count on through all volumes.
        $manga = trim($fields['Manga'] ?? '') |> strtolower(...);
        $stated = new StatedIssue(
            series: self::text($fields['Series'] ?? null, self::MAX_TEXT),
            number: self::text($fields['Number'] ?? null, self::MAX_NUMBER),
            volume: self::number($fields['Volume'] ?? null, 1, 9999),
            name: self::text($fields['Title'] ?? null, self::MAX_TEXT),
            date: $date,
            year: $date === null ? $year : null,
            rightToLeft: $manga === 'yesandrighttoleft',
            isChapter: str_starts_with($manga, 'yes'),
        );

        return $stated->toArray() === new StatedIssue()->toArray() ? null : $stated;
    }

    /** @return array<string, string> empty for a text that does not end as XML does */
    private static function fields(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        // The reader reports each error as a warning. LIBXML_NONET is for what a document type names; none is read.
        $reader = @XMLReader::XML($xml, null, LIBXML_NONET);
        $fields = [];
        while ($reader instanceof XMLReader && @$reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE || ($reader->depth === 0 && $reader->nodeType === XMLReader::ELEMENT && $reader->localName !== 'ComicInfo')) {
                return [];
            }
            if ($reader->depth === 0 && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement)) {
                return $fields;
            }
            if ($reader->depth === 1 && $reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, self::FIELDS, true)) {
                $fields[$reader->localName] ??= (string) @$reader->readString();
            }
        }

        return [];
    }

    private static function text(?string $text, int $length): ?string
    {
        $words = (string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text ?? '') |> GivenName::of(...);

        return $words === null || $words === '-1' ? null : mb_substr($words, 0, $length) |> mb_trim(...);
    }

    private static function number(?string $text, int $first, int $last): ?int
    {
        // `03` for a month is common, and no integer to filter_var().
        $number = preg_match('/^\s*(\d{1,9})\s*$/D', $text ?? '', $match) === 1 ? (int) $match[1] : null;

        return $number !== null && $number >= $first && $number <= $last ? $number : null;
    }

    private static function date(int $year, ?int $month, ?int $day): ?IssueDate
    {
        if ($month === null) {
            return null;
        }
        try {
            return $day === null ? IssueDate::month($year, $month) : IssueDate::day($year, $month, $day);
        } catch (InvalidArgumentException) {
            return IssueDate::month($year, $month);
        }
    }
}
