<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;

final readonly class SubtitleBurnInResolver
{
    public function __construct(
        private VideoSubtitleInventoryPort $inventory,
        private SubtitleAssetPreparationPort $preparation,
    ) {}

    /** @return array{burnIn: SubtitleBurnIn, revision: string} */
    public function resolve(PublicId $video, LibraryReadScope $scope, string $key, ?string $expectedRevision = null, int $offsetMs = 0): array
    {
        $asset = $this->inventory->resolve($video, $scope, $key);
        $bitmap = $asset !== null && in_array($asset->codec, ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle'], true);
        // A disc title burns in only a bitmap stream of the title; text is prepared from the source as a file.
        if ($asset === null || $asset->sourceKind === 'font' || ($asset->source->discTitle !== null && !$bitmap)) {
            throw new ConflictException('The selected subtitle is unavailable.', ['reason' => 'subtitle_unavailable']);
        }
        if ($expectedRevision !== null && $expectedRevision !== $asset->revision) {
            throw new ConflictException('The selected subtitle source changed.', ['reason' => 'subtitle_selection_stale']);
        }
        if ($bitmap) {
            $burnIn = new SubtitleBurnIn($asset->source->filePath, true, $asset->streamIndex, offsetMs: $offsetMs, coversFrame: $asset->codec === 'dvd_subtitle');

            return ['burnIn' => $burnIn, 'revision' => $asset->revision];
        }
        $fonts = [];
        foreach ($asset->fontKeys as $fontKey) {
            $fonts[] = $this->inventory->resolve($video, $scope, $fontKey) ?? throw new TranscodeStartupUnavailableException();
        }
        $path = $this->preparation->prepare($asset);
        $pending = $path === null;
        $fontDirectory = null;
        foreach ($fonts as $font) {
            $fontPath = $this->preparation->prepare($font);
            if ($fontPath === null) {
                $pending = true;
            } else {
                $fontDirectory = dirname($fontPath);
            }
        }
        if ($pending) {
            throw new SubtitleAssetPending('Subtitle preparation is in progress.');
        }
        return ['burnIn' => new SubtitleBurnIn($path, fontsDirectory: $fontDirectory, offsetMs: $offsetMs), 'revision' => $asset->revision];
    }
}
