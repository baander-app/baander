<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

use Normalizer;

/**
 * The text of a section as a search and a person read it, with the way back to the places. Letters have one
 * form (NFKC), invisible characters are gone, such as the hyphens inside of words, a block begins a line, and
 * a space stands for a picture.
 */
final readonly class ReadableText
{
    /** What a person does not read. The joiners stay: they divide the words of Persian. */
    private const string UNREAD = '/((?:(?![\x{200C}\x{200D}])[\p{Cf}\p{Co}\p{Cn}])+|\x{FFFC})/u';

    /**
     * What can change in a text that is not normalized: letters with marks of their own, and the blocks of Unicode
     * whose characters have another form for the same meaning. A letter outside of them passes in one piece with
     * its neighbours, because a section has hundreds of thousands.
     */
    private const string CHANGING = '/(\P{M}\p{M}+'
        . '|[\x{A0}\x{A8}\x{AA}\x{AF}\x{B2}-\x{B5}\x{B8}-\x{BA}\x{BC}-\x{BE}\x{132}\x{133}\x{13F}\x{140}\x{149}\x{17F}\x{1C4}-\x{1CC}\x{1F1}-\x{1F3}'
        . '\x{2000}-\x{200A}\x{2011}\x{2024}-\x{2026}\x{202F}\x{2033}-\x{2037}\x{2070}-\x{209C}\x{2100}-\x{2189}\x{2460}-\x{24FF}'
        . '\x{3000}\x{3200}-\x{33FF}\x{F900}-\x{FAFF}\x{FB00}-\x{FB4F}\x{FE30}-\x{FE6F}\x{FF01}-\x{FFEE}])/u';

    /**
     * @param list<array{int, int, bool}> $pieces where each piece begins in this text and in that of the section, in
     *                                            characters, and whether it stands for all of its characters at once
     */
    private function __construct(public string $text, private array $pieces, private int $length)
    {
    }

    public static function of(SectionText $section): self
    {
        $text = '';
        $pieces = [];
        $at = 0;
        $from = 0;
        $append = static function (string $piece, int $counted, bool $isWhole) use (&$text, &$pieces, &$at, &$from): void {
            $pieces[] = [$at, $from, $isWhole];
            $text .= $piece;
            $at += mb_strlen($piece);
            $from += $counted;
        };
        foreach (self::blocks($section) as $line => $block) {
            if ($line > 0 && $text !== '' && !str_ends_with($text, "\n")) {
                $append("\n", 0, true);
            }
            foreach (preg_split(self::UNREAD, $block, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [] as $number => $part) {
                if ($number % 2 === 1) {
                    $append($part === SectionText::PICTURE ? ' ' : '', mb_strlen($part), true);
                } elseif ($part !== '' && Normalizer::isNormalized($part, Normalizer::FORM_KC)) {
                    // Otherwise each syllable in the scripts of India and Thailand, which has a mark, would be a piece.
                    $append($part, mb_strlen($part), false);
                } else {
                    foreach (preg_split(self::CHANGING, $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $piece) {
                        if ($piece !== '') {
                            $append($index % 2 === 0 ? $piece : (string) Normalizer::normalize($piece, Normalizer::FORM_KC), mb_strlen($piece), $index % 2 === 1);
                        }
                    }
                }
            }
        }

        return new self($text, $pieces, $from);
    }

    /**
     * Where the characters of the section stand that a part of this text shows.
     *
     * @param int $start in characters
     * @param int $end   behind the last character
     *
     * @return array{int, int} the start and the end in the section
     */
    public function placesOf(int $start, int $end): array
    {
        [$at, $from, $isWhole] = $this->pieces[$this->pieceAt($start)] ?? [0, 0, false];
        $last = $this->pieceAt(max($start, $end - 1));
        [$lastAt, $lastFrom, $endsWhole] = $this->pieces[$last] ?? [0, 0, false];

        return [
            $from + ($isWhole ? 0 : $start - $at),
            $endsWhole ? $this->pieces[$last + 1][1] ?? $this->length : $lastFrom + $end - $lastAt,
        ];
    }

    private function pieceAt(int $character): int
    {
        [$low, $high] = [0, count($this->pieces) - 1];
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            [$low, $high] = $this->pieces[$middle][0] <= $character ? [$middle, $high] : [$low, $middle - 1];
        }

        return $low;
    }

    /** @return list<string> */
    private static function blocks(SectionText $section): array
    {
        $blocks = [];
        $start = 0;
        $read = 0;
        foreach ($section->blocks as $block) {
            if ($block > $start) {
                // A character has at most four bytes, so the copy is as small as the block and not as the section.
                $blocks[] = $piece = mb_substr(substr($section->text, $read, 4 * ($block - $start)), 0, $block - $start);
                $read += strlen($piece);
                $start = $block;
            }
        }

        return [...$blocks, substr($section->text, $read)];
    }
}
