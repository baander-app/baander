<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Service\VideoName\SidecarName;
use App\Catalog\Infrastructure\VideoSubtitleInventory;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Library\Application\Port\VideoSidecarIndexInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VideoSubtitleInventoryTest extends TestCase
{
    public function testDeniedSourceDoesNotReadProbeOrLibraryIndex(): void
    {
        $videos = $this->createMock(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(null);
        $videos->expects(self::never())->method('findByPublicId');
        $sidecars = $this->createMock(VideoSidecarIndexInterface::class);
        $sidecars->expects(self::never())->method('subtitlesForVideo');
        $files = $this->createMock(LibraryMediaFileResolverInterface::class);
        $files->expects(self::never())->method('resolve');
        $inventory = new VideoSubtitleInventory($videos, $sidecars, $files, new SidecarName());
        self::assertNull($inventory->tracks(new PublicId(), LibraryReadScope::none()));
        self::assertNull($inventory->resolve(new PublicId(), LibraryReadScope::none(), 's3'));
        self::assertNull($inventory->resolve(new PublicId(), LibraryReadScope::none(), 'f4'));
    }

    public function testInventoryRestrictsSidecarsToTheAuthorizedPlacementAndRefreshesIdentity(): void
    {
        $video = Video::create('/media/Title.With.Dots.mkv', 'video-revision');
        $video->updateProbe(['subtitleStreams' => [
            ['index' => 2, 'language' => 'eng', 'codec' => 'subrip', 'isSdh' => true],
            ['index' => 7, 'language' => 'eng', 'codec' => 'ass'],
        ], 'fontAttachments' => [
            ['index' => 9, 'codec' => 'ttf', 'filename' => 'font.ttf', 'mimeType' => 'font/ttf'],
        ]]);
        $library = new Uuid();
        $source = new VideoSourceMetadata(
            $video->getId(), (string) $video->getPublicId(), '/media/Title.With.Dots.mkv',
            'Title.With.Dots.mkv', 100, 'video/x-matroska', 'video-revision', 'matroska',
            'h264', 0, [], 1920, 1080, 24.0, 30.0,
            libraryId: $library, indexedPath: '/media/Title.With.Dots.mkv',
        );
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn($source);
        $videos->method('findByPublicId')->willReturn($video);
        $row = ['path' => '/media/Title.With.Dots.en.sdh.srt', 'relativePath' => 'Title.With.Dots.en.sdh.srt', 'hash' => 'first'];
        $rows = [
            $row,
            ['path' => '/media/child/Title.With.Dots.en.srt', 'relativePath' => 'child/Title.With.Dots.en.srt', 'hash' => 'child'],
            ['path' => '/media/Another.en.srt', 'relativePath' => 'Another.en.srt', 'hash' => 'other'],
            ['path' => '/media/Title.With.Dots.da.srt', 'relativePath' => 'Title.With.Dots.da.srt', 'hash' => 'outside'],
        ];
        $sidecars = $this->createMock(VideoSidecarIndexInterface::class);
        $sidecars->expects(self::atLeastOnce())->method('subtitlesForVideo')->with($library, $source->indexedPath)->willReturnCallback(static function () use (&$rows): array { return $rows; });
        $files = $this->createStub(LibraryMediaFileResolverInterface::class);
        $files->method('resolve')->willReturnCallback(static function (Uuid $id, string $path): string {
            if (str_contains($path, '.da.')) {
                throw new InvalidArgumentException('Outside library');
            }
            return $path;
        });
        $inventory = new VideoSubtitleInventory($videos, $sidecars, $files, new SidecarName());
        $scope = LibraryReadScope::none();
        $id = $video->getPublicId();
        $tracks = $inventory->tracks($id, $scope);
        self::assertCount(3, $tracks);
        self::assertSame(['s2', 's7'], array_column(array_slice($tracks, 0, 2), 'key'));
        self::assertSame('en', $tracks[0]['language']);
        self::assertTrue($tracks[0]['isSdh']);
        self::assertSame(['f9'], $tracks[1]['fontKeys']);
        self::assertSame('sidecar', $tracks[2]['sourceKind']);
        self::assertStringNotContainsString('Title', $tracks[2]['key']);
        $key = $tracks[2]['key'];
        self::assertSame('first', $inventory->resolve($id, $scope, $key)?->revision);
        self::assertSame($row['relativePath'], $inventory->resolve($id, $scope, $key)?->relativePath);
        $rows[0]['hash'] = 'replaced';
        self::assertSame('replaced', $inventory->resolve($id, $scope, $key)?->revision);
        $rows = [];
        self::assertNull($inventory->resolve($id, $scope, $key));
        self::assertSame(9, $inventory->resolve($id, $scope, 'f9')?->streamIndex);
        self::assertNull($inventory->resolve($id, $scope, 'f8'));
        self::assertNull($inventory->resolve($id, $scope, 's9'));
    }
}
