<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface SubtitleAssetDeliveryPort
{
    /**
     * Signs the asset's URL for the principal. With a party, the party's playback grant opens the
     * video's libraries once the principal's own show no asset, and the URL names the party inside
     * its signature.
     *
     * @return array{url: string, sig: string, exp: int, revision: string, sourceRevision: string, format: string, mimeType: string}
     */
    public function sign(PublicId $video, Uuid $principal, string $key, ?PublicId $party = null): array;

    /** @return array{path: string, mimeType: string}|null */
    public function file(PublicId $video, Uuid $principal, string $key, string $revision, string $format, ?PublicId $party = null): ?array;
}
