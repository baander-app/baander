<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What the chapters of a book depend on in one of its files. */
final readonly class PlayedFile
{
    /**
     * @param int           $length   in milliseconds
     * @param ?string       $title    the title tag
     * @param string        $stem     the file's name without its extension
     * @param list<Chapter> $chapters as the file lists them, with times from its beginning
     */
    public function __construct(
        public int $length,
        public ?string $title,
        public string $stem,
        public array $chapters = [],
    ) {}
}
