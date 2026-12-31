<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\DTO\ReadBook;
use App\Books\Domain\Service\StatedFacts;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Application\Service\OpenedFile;
use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\BookDocumentPortInterface;
use App\Transcode\Application\Port\Document\BookPlace;
use App\Transcode\Application\Port\Document\BookSection;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use RuntimeException;

/** Reads what a book says of itself, its text and its cover. A book without a cover stays readable. */
final readonly class BookFileReader
{
    private const string ZIP = "PK\x03\x04";

    /** The widest picture the image presets serve. */
    private const int COVER_WIDTH = 1200;

    /** A crafted table of contents of a few megabytes can hold a hundred thousand. */
    private const int MAX_CHAPTERS = 10_000;

    public function __construct(private BookDocumentPortInterface $documents)
    {
    }

    /**
     * @param string $path absolute and resolved
     *
     * @throws RuntimeException when the file cannot be opened or a program could not be run on it
     */
    public function read(string $path): ReadBook
    {
        $file = OpenedFile::at($path) ?? throw new RuntimeException('The file cannot be opened.');
        if ($file->head(strlen(self::ZIP)) !== self::ZIP) {
            return new ReadBook(BookCondition::Damaged);
        }
        $contents = $this->documents->read($path);
        $statement = $contents->statement;
        $condition = self::condition($contents);
        $sections = $condition === BookCondition::Readable
            ? array_map(static fn (BookSection $section): SectionText => new SectionText($section->text, $section->blocks), $contents->sections)
            : [];
        $cover = $condition === BookCondition::Readable ? $this->documents->cover($path, self::COVER_WIDTH) : null;

        return new ReadBook(
            $condition,
            StatedFacts::of(
                $statement->title,
                array_column($statement->authors, 'name'),
                $statement->series,
                $statement->number,
                $statement->year,
                $statement->publisher,
                $statement->language,
                $statement->description,
            ),
            StatedFacts::line($statement->identifier),
            $sections === [] ? new BookLayout() : self::layout($contents),
            $sections,
            $cover?->outcome === DocumentOutcome::Done ? $cover->jpeg : null,
        );
    }

    private static function condition(BookContents $contents): BookCondition
    {
        return match ($contents->outcome) {
            DocumentOutcome::Done => $contents->sections === [] ? BookCondition::Damaged : BookCondition::Readable,
            DocumentOutcome::Encrypted => BookCondition::Protected,
            DocumentOutcome::ConfinementUnavailable => BookCondition::Unsupported,
            DocumentOutcome::Damaged, DocumentOutcome::LimitReached => BookCondition::Damaged,
        };
    }

    private static function layout(BookContents $contents): BookLayout
    {
        $sections = array_map(static fn (BookSection $section): Section => new Section(
            mb_strlen($section->text),
            $section->linear,
            $section->fixedSize === null ? null : [$section->fixedSize->width, $section->fixedSize->height],
            $section->side,
        ), $contents->sections);
        $layout = new BookLayout($sections);
        $placeOf = static fn (?BookPlace $place): ?Place => $place === null ? null : $layout->nearest(new Place($place->section, $place->character));
        $chapters = [];
        foreach (array_slice($contents->chapters, 0, self::MAX_CHAPTERS) as $chapter) {
            $title = StatedFacts::line($chapter->title);
            if ($title !== null) {
                $chapters[] = new Chapter($title, max(0, $chapter->depth), $placeOf($chapter->place));
            }
        }

        return new BookLayout($sections, $chapters, $placeOf($contents->backMatter), $contents->statement->rightToLeft);
    }
}
