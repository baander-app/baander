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
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VideoSubtitleInventoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-subtitle-inventory-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        file_put_contents($this->root . '/Title.With.Dots.mkv', 'video1');
        file_put_contents($this->root . '/Title.With.Dots.en.sdh.srt', 'first!');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->root);
    }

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
        $video = Video::create($this->root . '/Title.With.Dots.mkv', 'video-revision');
        $video->updateProbe(['subtitleStreams' => [
            ['index' => 2, 'language' => 'eng', 'codec' => 'subrip', 'isSdh' => true],
            ['index' => 7, 'language' => 'eng', 'codec' => 'ass'],
        ], 'fontAttachments' => [
            ['index' => 9, 'codec' => 'ttf', 'filename' => 'font.ttf', 'mimeType' => 'font/ttf'],
        ]]);
        $library = new Uuid();
        $source = new VideoSourceMetadata(
            $video->getId(), (string) $video->getPublicId(), $this->root . '/Title.With.Dots.mkv',
            'Title.With.Dots.mkv', 100, 'video/x-matroska', 'video-revision', 'matroska',
            'h264', 0, [], 1920, 1080, 24.0, 30.0,
            libraryId: $library, indexedPath: $this->root . '/Title.With.Dots.mkv',
        );
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn($source);
        $videos->method('findByPublicId')->willReturn($video);
        $row = ['path' => $this->root . '/Title.With.Dots.en.sdh.srt', 'relativePath' => 'Title.With.Dots.en.sdh.srt', 'hash' => 'first'];
        $rows = [
            $row,
            ['path' => $this->root . '/child/Title.With.Dots.en.srt', 'relativePath' => 'child/Title.With.Dots.en.srt', 'hash' => 'child'],
            ['path' => $this->root . '/Another.en.srt', 'relativePath' => 'Another.en.srt', 'hash' => 'other'],
            ['path' => $this->root . '/Title.With.Dots.da.srt', 'relativePath' => 'Title.With.Dots.da.srt', 'hash' => 'outside'],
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
        $keys = array_column($tracks, 'key');
        self::assertSame(['s2', 's7'], array_slice($keys, 0, 2));
        self::assertSame('en', $tracks[0]['language']);
        self::assertTrue($tracks[0]['isSdh']);
        self::assertSame(['f9'], $tracks[1]['fontKeys']);
        self::assertSame('sidecar', $tracks[2]['sourceKind']);
        self::assertStringNotContainsString('Title', $tracks[2]['key']);
        $key = $tracks[2]['key'];
        self::assertMatchesRegularExpression('/^x[0-9a-f]{32}$/D', $key);
        self::assertSame(
            [['s2' => ['codec' => 'subrip', 'streamIndex' => 2], 's7' => ['codec' => 'ass', 'streamIndex' => 7]], []],
            [$inventory->resolve($id, $scope, 's2')?->textStreams, $inventory->resolve($id, $scope, $key)?->textStreams],
            'An embedded track names the text its reading can write besides; a file beside the video holds one.',
        );
        foreach ($tracks as $track) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $track['listingRevision']);
        }
        $firstAsset = $inventory->resolve($id, $scope, $key);
        self::assertNotNull($firstAsset);
        $firstRevision = $firstAsset->revision;
        $sourceStat = stat($source->filePath);
        self::assertIsArray($sourceStat);
        $fingerprint = implode(':', [
            $sourceStat['dev'], $sourceStat['ino'], $sourceStat['size'], $sourceStat['mtime'], $sourceStat['ctime'],
        ]);
        self::assertSame($fingerprint, $firstAsset->sourceFingerprint);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $firstAsset->sidecarContentDigest ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $firstRevision);
        $sourceRevision = $firstAsset->sourceRevision;
        self::assertNotNull($sourceRevision);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $sourceRevision);
        self::assertSame($sourceRevision, $inventory->resolve($id, $scope, 's2')?->sourceRevision);
        self::assertSame($sourceRevision, $inventory->resolve($id, $scope, 'f9')?->sourceRevision);
        self::assertNotSame($firstRevision, $sourceRevision);
        self::assertSame($firstRevision, $inventory->resolve($id, $scope, $key)->revision);
        self::assertSame($tracks[2]['listingRevision'], $inventory->resolve($id, $scope, $key)->listingRevision);
        self::assertSame($tracks[0]['listingRevision'], $inventory->resolve($id, $scope, 's2')->listingRevision);
        self::assertSame($row['relativePath'], $inventory->resolve($id, $scope, $key)->relativePath);
        self::assertSame($row['path'], $inventory->resolve($id, $scope, $key)->resolvedPath);
        self::assertArrayNotHasKey('resolvedPath', $tracks[2]);
        self::assertArrayNotHasKey('relativePath', $tracks[2]);
        $sidecarPath = $row['path'];
        $modifiedAt = filemtime($sidecarPath);
        rename($sidecarPath, $sidecarPath . '.other');
        symlink($sidecarPath . '.other', $sidecarPath);
        $swapped = $inventory->resolve($id, $scope, $key);
        self::assertNull($swapped, 'A sidecar swapped for a link after it was resolved is not read.');
        unlink($sidecarPath);
        rename($sidecarPath . '.other', $sidecarPath);
        file_put_contents($sidecarPath, 'second');
        touch($sidecarPath, $modifiedAt);
        $replacedRevision = $inventory->resolve($id, $scope, $key)->revision;
        self::assertNotSame($firstRevision, $replacedRevision);
        self::assertSame($sourceRevision, $inventory->resolve($id, $scope, $key)->sourceRevision);
        $rows[0]['hash'] = 'reindexed';
        self::assertNotSame($replacedRevision, $inventory->resolve($id, $scope, $key)->revision);
        $embeddedRevision = $inventory->resolve($id, $scope, 's2')->revision;
        $fontRevision = $inventory->resolve($id, $scope, 'f9')->revision;
        $videoModifiedAt = filemtime($source->filePath);
        file_put_contents($this->root . '/replacement.mkv', 'video2');
        touch($this->root . '/replacement.mkv', $videoModifiedAt);
        rename($this->root . '/replacement.mkv', $source->filePath);
        self::assertNotSame($embeddedRevision, $inventory->resolve($id, $scope, 's2')->revision);
        self::assertNotSame($tracks[0]['listingRevision'], $inventory->tracks($id, $scope)[0]['listingRevision']);
        self::assertNotSame($tracks[2]['listingRevision'], $inventory->tracks($id, $scope)[2]['listingRevision']);
        self::assertNotSame($fontRevision, $inventory->resolve($id, $scope, 'f9')->revision);
        self::assertSame('video-revision', $source->hash);
        $newSourceRevision = $inventory->resolve($id, $scope, $key)->sourceRevision;
        self::assertNotSame($sourceRevision, $newSourceRevision);
        self::assertSame($newSourceRevision, $inventory->resolve($id, $scope, 's2')->sourceRevision);
        self::assertSame($newSourceRevision, $inventory->resolve($id, $scope, 'f9')->sourceRevision);
        $rows = [];
        self::assertNull($inventory->resolve($id, $scope, $key));
        self::assertSame(9, $inventory->resolve($id, $scope, 'f9')->streamIndex);
        self::assertNull($inventory->resolve($id, $scope, 'f8'));
        self::assertNull($inventory->resolve($id, $scope, 's9'));
    }

    /**
     * A DVD title as FFmpeg's DVD demuxer probes it: English and Spanish subpicture streams after the
     * video and two audio streams. A text stream and a font would be read from the source as a file.
     */
    public function testADiscTitleListsItsBitmapStreamsUnderTheDiscRevision(): void
    {
        $folder = $this->root . '/VIDEO_TS';
        mkdir($folder);
        $video = Video::create('disc:backup:dvd:title:1', 'disc:backup:dvd:title:1');
        $video->updateProbe(['subtitleStreams' => [
            ['index' => 3, 'language' => 'eng', 'codec' => 'dvd_subtitle'],
            ['index' => 4, 'language' => 'spa', 'codec' => 'dvd_subtitle'],
            ['index' => 5, 'language' => 'eng', 'codec' => 'subrip'],
        ], 'fontAttachments' => [
            ['index' => 9, 'codec' => 'ttf', 'filename' => 'font.ttf', 'mimeType' => 'font/ttf'],
        ]]);
        $source = fn(string $hash): VideoSourceMetadata => new VideoSourceMetadata(
            $video->getId(), (string) $video->getPublicId(), $folder, 'VIDEO_TS', 0, 'application/octet-stream',
            $hash, 'dvdvideo', 'mpeg2video', 0, [], 720, 480, 29.97, 9141.4,
            libraryId: new Uuid(), indexedPath: $this->root, discTitle: new DiscTitle(DiscFormat::Dvd, 1),
        );
        $current = $source(str_repeat('a', 32));
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturnCallback(static function () use (&$current): VideoSourceMetadata { return $current; });
        $videos->method('findByPublicId')->willReturn($video);
        $sidecars = $this->createMock(VideoSidecarIndexInterface::class);
        $sidecars->expects(self::never())->method('subtitlesForVideo');
        $inventory = new VideoSubtitleInventory($videos, $sidecars, $this->createStub(LibraryMediaFileResolverInterface::class), new SidecarName());
        $id = $video->getPublicId();
        $scope = LibraryReadScope::none();

        try {
            $tracks = $inventory->tracks($id, $scope);

            self::assertNotNull($tracks);
            self::assertSame(['s3', 's4'], array_column($tracks, 'key'));
            self::assertSame(['en', 'es'], array_column($tracks, 'language'));
            self::assertSame([false, false], array_column($tracks, 'isText'));
            self::assertSame(['embedded', 'embedded'], array_column($tracks, 'sourceKind'));
            self::assertSame([[], []], array_column($tracks, 'fontKeys'));
            $spanish = $inventory->resolve($id, $scope, 's4');
            self::assertNotNull($spanish);
            self::assertSame([4, 'dvd_subtitle', 'embedded', $folder], [$spanish->streamIndex, $spanish->codec, $spanish->sourceKind, $spanish->source->filePath]);
            self::assertSame($tracks[1]['listingRevision'], $spanish->revision);
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $spanish->revision);
            self::assertNotSame($spanish->revision, $inventory->resolve($id, $scope, 's3')?->revision);
            self::assertNull($inventory->resolve($id, $scope, 's5'));
            self::assertNull($inventory->resolve($id, $scope, 'f9'));

            file_put_contents($folder . '/VIDEO_TS.BUP', 'written later');
            self::assertSame($spanish->revision, $inventory->resolve($id, $scope, 's4')?->revision, 'A file written into the backup is no new revision.');
            $current = $source(str_repeat('b', 32));
            self::assertNotSame($spanish->revision, $inventory->resolve($id, $scope, 's4')->revision, 'A new disc revision is.');
            $video->updateProbe([]);
            self::assertSame([], $inventory->tracks($id, $scope), 'A title bound without a probe lists nothing.');
        } finally {
            array_map(unlink(...), glob($folder . '/*') ?: []);
            rmdir($folder);
        }
    }
}
