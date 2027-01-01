<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** An episode whose file is to come, as it was when its turn began. */
final readonly class EpisodeToFetch
{
    /**
     * @param string                                                                                  $address     which can hold the key of a subscriber
     * @param ?int                                                                                    $size        as the feed states it
     * @param bool                                                                                    $isWanted    whether a member asked for it
     * @param bool                                                                                    $isUndivided whether its publisher sends no parts
     * @param array{url: string, etag: ?string, modified: ?string, total: ?int}|null $part        what the server holds of it
     */
    public function __construct(
        public Uuid $episode,
        public PublicId $publicId,
        public Uuid $library,
        public Uuid $show,
        #[\SensitiveParameter]
        public string $address,
        public ?int $size,
        public bool $isWanted,
        public bool $isUndivided,
        #[\SensitiveParameter]
        public ?array $part,
        public int $partBytes,
    ) {}
}
