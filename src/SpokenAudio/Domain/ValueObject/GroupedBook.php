<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

final readonly class GroupedBook
{
    /**
     * @param string                          $folder the folder of the book, above those of its discs and parts; loose books share theirs
     * @param non-empty-list<SpokenAudioFile> $files  in the order in which they play
     */
    public function __construct(
        public string $folder,
        public BookName $name,
        public array $files,
    ) {}
}
