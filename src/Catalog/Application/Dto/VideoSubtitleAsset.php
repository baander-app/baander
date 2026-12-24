<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;

final readonly class VideoSubtitleAsset
{
    public function __construct(
        public VideoSourceMetadata $source,
        public string $key,
        public string $codec,
        public string $sourceKind,
        public string $revision,
        public ?int $streamIndex = null,
        public ?Uuid $libraryId = null,
        public ?string $relativePath = null,
        public ?string $mimeType = null,
        /** @var list<string> */
        public array $fontKeys = [],
        public ?string $listingRevision = null,
        public ?string $sourceFingerprint = null,
        public ?string $sidecarContentDigest = null,
        public ?string $sourceRevision = null,
        public ?string $resolvedPath = null,
        /** The language a file beside the video names, in SubtitleLanguage's form. */
        public string $language = 'und',
        /** @var array<string, array{codec: string, streamIndex: int}> every text stream inside the source of an embedded text stream, this one included, by key */
        public array $textStreams = [],
    ) {}
}
