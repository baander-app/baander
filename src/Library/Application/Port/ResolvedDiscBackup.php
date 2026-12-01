<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

/** Real paths inside the library root of one disc backup. */
final readonly class ResolvedDiscBackup
{
    /**
     * @param string $backupPath the backup as observed: the ISO image, or the `VIDEO_TS` or `BDMV` folder
     * @param string $inputPath  what disc readers open: the ISO image, the `VIDEO_TS` folder, or the
     *                           folder that holds `BDMV`, because libbluray reads a disc from its root
     */
    public function __construct(
        public string $backupPath,
        public string $inputPath,
    ) {
    }
}
