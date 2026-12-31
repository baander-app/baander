<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

use App\Shared\Domain\Service\UnaccentedText;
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

    /** The text in the form in which words are found, with a character for each of it. */
    public string $compared;

    /**
     * @param list<array{int, int, bool}> $pieces where each piece begins in this text and in that of the section, in
     *                                            characters, and whether it stands for all of its characters at once
     */
    private function __construct(public string $text, private array $pieces, private int $length)
    {
        $this->compared = UnaccentedText::of($text);
    }

    public static function of(SectionText $section): self
    {
        static $changing = self::changing();

        $text = '';
        $pieces = [];
        $at = 0;
        $from = 0;
        $append = static function (string $piece, int $counted, bool $isWhole) use (&$text, &$pieces, &$at, &$from): void {
            // One that goes on where the last one ends needs no entry.
            if ($isWhole || $pieces === [] || $pieces[array_key_last($pieces)][2]) {
                $pieces[] = [$at, $from, $isWhole];
            }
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
                    foreach (preg_split($changing, $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $piece) {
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

    /**
     * An expression for what can change in a text that is not normalized: letters with marks of their own, Korean
     * letters that are one syllable, and characters that have another form for the same meaning. A letter outside of
     * them passes in one piece with its neighbours, because a section has hundreds of thousands.
     */
    private static function changing(): string
    {
        $class = '';
        // All but the surrogates.
        foreach ([[0x80, 0xD7FF], [0xE000, 0x2FFFF]] as [$first, $last]) {
            for ($code = $first; $code <= $last; ++$code) {
                $character = mb_chr($code);
                if (!Normalizer::isNormalized($character, Normalizer::FORM_KC)) {
                    $class .= $character;
                }
            }
        }

        return '/([\x{1100}-\x{115F}][\x{1160}-\x{11A7}][\x{11A8}-\x{11FF}]?|\P{M}\p{M}+|[' . $class . '])/u';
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
