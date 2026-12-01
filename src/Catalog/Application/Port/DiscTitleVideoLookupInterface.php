<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Resolves between disc titles and their Videos for authored disc navigation. Both directions
 * answer only for a title that can play now; the caller has checked the viewer's access.
 */
interface DiscTitleVideoLookupInterface
{
    /** Null for a file's Video, an unknown Video, or a disc title that cannot play now. */
    public function discSourceForVideo(PublicId $videoPublicId): ?DiscTitleSource;

    /** Null when the backup has no bound title with that key that can play now. */
    public function videoForTitle(Uuid $backupId, string $titleKey): ?DiscTitleSource;
}
