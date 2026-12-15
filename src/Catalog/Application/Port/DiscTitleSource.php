<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;

/** One available title of a disc backup and the Video that plays it. */
final readonly class DiscTitleSource
{
    /**
     * @param string      $libraryRoot        the library's real root, beneath which the disc menu runtime opens the backup
     * @param string      $backupRelativePath the backup's real path below the library root: the ISO image, or the `VIDEO_TS`
     *                                        or `BDMV` folder; `.` when the backup is the root
     * @param string      $titleKey           `dvd:title:N` or `bluray:playlist:NNNNN`, as the disc metadata reader reports it
     * @param int         $titleNumber        the DVD title number or the Blu-ray playlist number
     * @param list<float> $chapterStarts      seconds on the title's timeline; chapter N starts at index N-1
     */
    public function __construct(
        public Uuid $backupId,
        public Uuid $libraryId,
        public string $libraryRoot,
        public string $backupRelativePath,
        public DiscFormat $format,
        public string $titleKey,
        public int $titleNumber,
        public PublicId $videoPublicId,
        public array $chapterStarts,
    ) {
    }
}
