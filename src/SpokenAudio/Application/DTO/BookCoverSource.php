<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** Where the picture of a book can be: in its folder, and in its audio files. */
final readonly class BookCoverSource
{
    /**
     * @param string|null  $folder null when the book shares its folder with others
     * @param list<string> $files  the audio files that hold a picture, in playing order
     */
    public function __construct(
        public Uuid $bookId,
        public ?string $folder,
        public array $files,
    ) {}
}
