<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

/** What the server holds of a file after a turn. */
final readonly class FetchedPart
{
    /**
     * @param array{url: string, etag: ?string, modified: ?string, total: ?int} $part
     * @param bool                                                                            $beganAnew although a part was there, so its publisher sends none
     */
    public function __construct(
        public bool $isComplete,
        public int $bytes,
        #[\SensitiveParameter]
        public array $part,
        public bool $beganAnew,
    ) {}
}
