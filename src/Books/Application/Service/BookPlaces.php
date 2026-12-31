<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\Port\BookTextsInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\PlacedMark;
use App\Books\Domain\Model\BookMark;
use App\Books\Domain\Service\PlaceFinder;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;

/**
 * Turns the stored places of members into those of the text that is shown now. The two differ after a file was
 * replaced or read by newer rules, and when another file of the book is shown. The stored place stays as it was,
 * so that the way back to the former text is never lost.
 */
final readonly class BookPlaces
{
    public function __construct(private BookTextsInterface $texts)
    {
    }

    /** @param int $length of the passage that begins at the place, 0 for the place alone */
    public function anchor(ResolvedBookFile $file, Place $place, int $length = 0): Anchor
    {
        return Anchor::in($this->section($file, $place->section), $place, (string) $file->numbering, $length, $file->layout->shareOfAll($place));
    }

    public function section(ResolvedBookFile $file, int $section): SectionText
    {
        return $this->texts->of($file->id, [$section])[$section] ?? new SectionText('');
    }

    public function place(ResolvedBookFile $file, Anchor $anchor): Place
    {
        return $anchor->numbering === $file->numbering ? $anchor->place : new PlaceFinder($file->layout, $this->texts->of($file->id))->place($anchor);
    }

    /**
     * @param list<BookMark> $marks of the book of the file
     *
     * @return list<PlacedMark> in the same order
     */
    public function marks(ResolvedBookFile $file, array $marks): array
    {
        $isMoved = static fn (BookMark $mark): bool => $mark->anchor->numbering !== $file->numbering;
        $sections = array_any($marks, $isMoved) ? $this->texts->of($file->id) : [];
        $finder = new PlaceFinder($file->layout, $sections);

        return array_map(static function (BookMark $mark) use ($file, $sections, $finder, $isMoved): PlacedMark {
            $place = $mark->anchor->place;
            $length = $mark->highlight?->length();
            $text = $mark->highlight?->text;
            if ($isMoved($mark) && $mark->highlight === null) {
                $place = $finder->place($mark->anchor);
            } elseif ($isMoved($mark) && $mark->highlight !== null) {
                [$place, $passage] = $finder->passage($mark->anchor, $mark->highlight->passage);
                $length = mb_strlen($passage);
                if ($passage !== $mark->highlight->passage) {
                    $text = ($sections[$place->section] ?? null)?->slice($place->character, $place->character + $length)->prose() ?? $text;
                }
            }

            return new PlacedMark(
                $mark,
                $place,
                $length === null ? null : $place->character + $length,
                $text,
                $file->layout->chapterAt($place),
                $file->layout->share($place),
            );
        }, $marks);
    }
}
