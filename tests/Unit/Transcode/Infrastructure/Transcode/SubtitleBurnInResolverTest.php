<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Infrastructure\Transcode\SubtitleBurnInResolver;
use PHPUnit\Framework\TestCase;

final class SubtitleBurnInResolverTest extends TestCase
{
    public function testColdAssQueuesEveryFontAndTheSameSelectionCompletesAfterPreparation(): void
    {
        $id = new PublicId();
        $source = new VideoSourceMetadata(new Uuid(), $id->toString(), '/library/movie.mkv', 'movie.mkv', 100, 'video/x-matroska', 'revision', 'matroska', 'h264', 0, [], 640, 360, 24.0, 8.0);
        $assets = [
            's2' => new VideoSubtitleAsset($source, 's2', 'ass', 'embedded', 'revision', 2, fontKeys: ['f3', 'f4']),
            'f3' => new VideoSubtitleAsset($source, 'f3', 'ttf', 'font', 'revision', 3),
            'f4' => new VideoSubtitleAsset($source, 'f4', 'ttf', 'font', 'revision', 4),
        ];
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturnCallback(static fn(PublicId $video, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset => $assets[$key] ?? null);
        $state = new class { public bool $ready = false; };
        $queued = [];
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::exactly(6))->method('prepare')->willReturnCallback(static function (VideoSubtitleAsset $asset) use ($state, &$queued): ?string {
            $queued[] = $asset->key;
            return $state->ready ? '/cache/movie/' . $asset->key . ($asset->sourceKind === 'font' ? '.font' : '.ass') : null;
        });
        $resolver = new SubtitleBurnInResolver($inventory, $preparation);
        foreach ([['s2', 'previous-revision', 'subtitle_selection_stale'], ['s9', 'revision', 'subtitle_unavailable']] as [$key, $revision, $reason]) {
            try {
                $resolver->resolve($id, LibraryReadScope::unrestricted(), $key, $revision);
                self::fail('Replaced or deleted selections must be rejected before preparation.');
            } catch (ConflictException $error) {
                self::assertSame($reason, $error->details['reason']);
            }
        }
        self::assertSame([], $queued);
        try {
            $resolver->resolve($id, LibraryReadScope::unrestricted(), 's2', offsetMs: 750);
            self::fail('Cold assets must be explicitly pending.');
        } catch (SubtitleAssetPending) {
            self::assertSame(['s2', 'f3', 'f4'], $queued);
        }
        $state->ready = true;
        $result = $resolver->resolve($id, LibraryReadScope::unrestricted(), 's2', offsetMs: 750);
        self::assertSame('/cache/movie/s2.ass', $result['burnIn']->path);
        self::assertSame('/cache/movie', $result['burnIn']->fontsDirectory);
        self::assertSame(750, $result['burnIn']->offsetMs);
        self::assertSame('revision', $result['revision']);
    }

    public function testADiscTitleSubtitleIsNeverBurnedIn(): void
    {
        $id = new PublicId();
        $source = new VideoSourceMetadata(new Uuid(), $id->toString(), '/library/Heat/VIDEO_TS', 'VIDEO_TS', 0, 'application/octet-stream',
            str_repeat('a', 64), 'dvdvideo', 'mpeg2video', 0, [], 720, 480, 29.97, 5400.0, discTitle: new DiscTitle(DiscFormat::Dvd, 1));
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturn(new VideoSubtitleAsset($source, 's3', 'dvd_subtitle', 'embedded', 'revision', 3));
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::never())->method('prepare');

        try {
            new SubtitleBurnInResolver($inventory, $preparation)->resolve($id, LibraryReadScope::unrestricted(), 's3');
            self::fail('A disc title subtitle resolved for burn-in.');
        } catch (ConflictException $error) {
            self::assertSame('subtitle_unavailable', $error->details['reason']);
        }
    }
}
