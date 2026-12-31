<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueFileType;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use App\Reading\Domain\ValueObject\StatedIssue;

/** Names the title and the issue of a file: a PDF by its file name, a comic by what it says of itself, and by its name where it says nothing. */
final readonly class IssueFileNaming
{
    /** More digits than any issue number has, and few enough for the column. */
    private const int MAX_NUMBER_DIGITS = 9;

    /** A volume with four digits is the year in which the series began. */
    private const int FIRST_YEAR = 1000;

    public function __construct(private IssueNameParser $magazines, private ComicNameParser $comics)
    {
    }

    /** @param string $relativePath below the folder of the library */
    public function of(string $relativePath, ?StatedIssue $stated): ParsedIssueName
    {
        return IssueFileType::of($relativePath)->kind() === IssueKind::Magazine
            ? basename($relativePath) |> $this->magazines->parse(...)
            : self::comic($this->comics->parse($relativePath) |> ($stated ?? new StatedIssue())->completedFrom(...), $relativePath);
    }

    /**
     * What all files of an issue say of it together. What the files of a comic state wins over the names of all.
     * Among the statements, and among the names, one with a number goes first, because its year is that of the number.
     *
     * @param list<IssueCopy> $copies the oldest first
     */
    public function designationOf(IssueKind $kind, array $copies): IssueDesignation
    {
        if ($kind === IssueKind::Magazine) {
            return array_reduce(
                $copies,
                fn (IssueDesignation $known, IssueCopy $copy): IssueDesignation => $known->completedFrom($this->of($copy->getRelativePath(), null)->designation),
                new IssueDesignation(),
            );
        }
        $stated = array_map(static fn (IssueCopy $copy): ?StatedIssue => $copy->getContents()->stated, $copies) |> array_filter(...) |> array_values(...);
        $named = array_map(fn (IssueCopy $copy): StatedIssue => $this->comics->parse($copy->getRelativePath()), $copies);

        return array_reduce(
            [...self::numberedFirst($stated), ...self::numberedFirst($named)],
            static fn (StatedIssue $known, StatedIssue $next): StatedIssue => $known->completedFrom($next),
            new StatedIssue(),
        ) |> (static fn (StatedIssue $issue): IssueDesignation => self::comic($issue, '')->designation);
    }

    /**
     * @param list<StatedIssue> $statements
     *
     * @return list<StatedIssue>
     */
    private static function numberedFirst(array $statements): array
    {
        usort($statements, static fn (StatedIssue $one, StatedIssue $other): int => ($other->number !== null) <=> ($one->number !== null));

        return $statements;
    }

    private static function comic(StatedIssue $issue, string $relativePath): ParsedIssueName
    {
        [$number, $volume] = [$issue->number, $issue->volume];
        if ($number === null && $volume !== null && $volume < self::FIRST_YEAR) {
            [$number, $volume] = [(string) $volume, null];
        }
        $isWhole = $number !== null && ctype_digit($number) && strlen($number) <= self::MAX_NUMBER_DIGITS;

        return new ParsedIssueName(
            self::title($issue->series ?? basename($relativePath), $issue->isChapter ? null : $volume),
            new IssueDesignation(
                date: $issue->date,
                number: $isWhole ? (int) $number : null,
                year: $issue->year,
                name: $isWhole || $number === null ? $issue->name : trim($number . ' ' . $issue->name),
            ),
        );
    }

    /** The first volume adds nothing, and neither does one that the title has. */
    private static function title(string $series, ?int $volume): string
    {
        if ($volume === null || $volume <= 1 || preg_match('/(?:\(|\bv|\bvol\.?\s*|\bvolume\s*)0*' . $volume . '\)?$/iD', $series) === 1) {
            return $series;
        }

        return $volume < self::FIRST_YEAR ? sprintf('%s, Vol. %d', $series, $volume) : sprintf('%s (%d)', $series, $volume);
    }
}
