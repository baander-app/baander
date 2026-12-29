<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure;

use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Domain\ValueObject\CoverFingerprint;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CoverFingerprinterInterface::class)]
final readonly class GdCoverFingerprinter implements CoverFingerprinterInterface
{
    public function of(string $jpeg): ?CoverFingerprint
    {
        $picture = @imagecreatefromstring($jpeg);
        if ($picture === false) {
            return null;
        }
        // Resampling averages the source pixels of a cell, so grain and compression cancel out.
        $grid = imagecreatetruecolor(CoverFingerprint::COLUMNS, CoverFingerprint::ROWS);
        imagecopyresampled(
            $grid, $picture, 0, 0, 0, 0,
            CoverFingerprint::COLUMNS, CoverFingerprint::ROWS, imagesx($picture), imagesy($picture),
        );
        $brightness = [];
        for ($row = 0; $row < CoverFingerprint::ROWS; ++$row) {
            for ($column = 0; $column < CoverFingerprint::COLUMNS; ++$column) {
                $color = (int) imagecolorat($grid, $column, $row);
                // The luma weights of ITU-R BT.601, in thousandths.
                $brightness[] = 299 * (($color >> 16) & 0xFF) + 587 * (($color >> 8) & 0xFF) + 114 * ($color & 0xFF);
            }
        }

        return CoverFingerprint::fromBrightness($brightness);
    }
}
