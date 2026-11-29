<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface SubtitleAssetDeliveryPort
{
    /** @return array{url: string, sig: string, exp: int, revision: string, sourceRevision: string, format: string, mimeType: string} */
    public function sign(PublicId $video, Uuid $principal, string $key): array;

    /** @return array{path: string, mimeType: string}|null */
    public function file(PublicId $video, Uuid $principal, string $key, string $revision, string $format): ?array;
}
