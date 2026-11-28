<?php

declare(strict_types=1);

namespace App\Catalog\Application\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class IntroPlacement
{
    /** @param array<string, mixed> $probe
     * @param list<array{episodeId: string, seasonNumber: ?int, episodeNumber: ?int}> $fileEpisodes
     */
    public function __construct(
        public Uuid $linkId,
        public Uuid $libraryId,
        public Uuid $episodeId,
        public Uuid $videoId,
        public PublicId $episodePublicId,
        public PublicId $videoPublicId,
        public string $fileHash,
        public string $path,
        public array $probe,
        public ?int $durationMs,
        public Uuid $placementId,
        public PublicId $placementPublicId,
        public ?int $episodeNumber = null,
        public string $episodeTitle = '',
        public ?int $seasonNumber = null,
        public array $fileEpisodes = [],
        /** @var array<string,string> */
        public array $episodePublicIds = [],
    ) {
    }
}
