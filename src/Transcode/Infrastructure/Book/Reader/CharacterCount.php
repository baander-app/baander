<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Dom\Element;
use Dom\Text;

/**
 * The characters of a section, by which every client finds a place: the text below `body` without readings,
 * a run of white space as one character and none at the start, and a picture as U+FFFC. The engine of the
 * clients counts by the same rule, and tests/Fixtures/Books/character-count.json holds both to it.
 */
final class CharacterCount
{
    public const string PICTURE = "\u{FFFC}";

    public const string XHTML = 'http://www.w3.org/1999/xhtml';
    public const string SVG = 'http://www.w3.org/2000/svg';
    public const string MATHML = 'http://www.w3.org/1998/Math/MathML';

    private string $text = '';

    private int $length = 0;

    /** At the start, too, where a run counts as none. */
    private bool $isInSpace = true;

    private bool $isBlockStart = false;

    /** @var list<int> */
    private array $blocks = [];

    /** @var array<string, int|null> null until the character comes that the element stands before */
    private array $places = [];

    /** @var list<string> */
    private array $waiting = [];

    public static function of(Element $body): self
    {
        $count = new self();
        $count->walk($body);

        return $count;
    }

    /** Whether the contents of an element are left out. */
    public static function isReading(?string $namespace, string $name): bool
    {
        return $namespace === self::XHTML && ($name === 'rt' || $name === 'rp');
    }

    /** Whether an element counts as one character, whatever is in it. */
    public static function isPicture(?string $namespace, string $name): bool
    {
        return match ($namespace) {
            self::XHTML => $name === 'img',
            self::SVG => $name === 'svg',
            self::MATHML => $name === 'math',
            default => false,
        };
    }

    public function text(string $data): void
    {
        $counted = (string) preg_replace('/[\t\n\f\r ]+/', ' ', $data);
        if ($this->isInSpace && str_starts_with($counted, ' ')) {
            $counted = substr($counted, 1);
        }
        if ($counted === '') {
            return;
        }
        if ($counted !== ' ') {
            $this->settle($this->length + ($counted[0] === ' ' ? 1 : 0));
        }
        $this->text .= $counted;
        $this->length += mb_strlen($counted, 'UTF-8');
        $this->isInSpace = str_ends_with($counted, ' ');
    }

    public function picture(): void
    {
        $this->settle($this->length);
        $this->text .= self::PICTURE;
        ++$this->length;
        $this->isInSpace = false;
    }

    /** A paragraph or another block begins or ends here. */
    public function block(): void
    {
        $this->isBlockStart = true;
    }

    /**
     * An element of this id begins here. The first one of an id keeps it, as in a browser.
     *
     * @param bool $isInside whether it is a part of the picture that was counted last
     */
    public function mark(string $id, bool $isInside = false): void
    {
        if (array_key_exists($id, $this->places)) {
            return;
        }
        $this->places[$id] = $isInside ? $this->length - 1 : null;
        if (!$isInside) {
            $this->waiting[] = $id;
        }
    }

    public function contents(): string
    {
        return $this->text;
    }

    public function length(): int
    {
        return $this->length;
    }

    /** @return list<int> the first character of each block */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /** The first character of an element that is no white space, or the last one of the section. */
    public function place(string $id): ?int
    {
        return array_key_exists($id, $this->places) ? $this->places[$id] ?? max(0, $this->length - 1) : null;
    }

    private function settle(int $place): void
    {
        if ($this->isBlockStart || $this->length === 0) {
            $this->blocks[] = $place;
            $this->isBlockStart = false;
        }
        foreach ($this->waiting as $id) {
            $this->places[$id] = $place;
        }
        $this->waiting = [];
    }

    private function walk(Element $element): void
    {
        for ($node = $element->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof Text) {
                $this->text($node->data);
            } elseif ($node instanceof Element && self::isPicture($node->namespaceURI, $node->localName)) {
                $this->picture();
            } elseif ($node instanceof Element && !self::isReading($node->namespaceURI, $node->localName)) {
                $this->walk($node);
            }
        }
    }
}
