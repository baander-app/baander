<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\QoL;

use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\QoL\Domain\Port\QualityLadderPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Infrastructure\QoL\QualityFilteringStreamingDecorator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class QualityFilteringStreamingDecoratorTest extends TestCase
{
    private const array THROUGH_4K = ['360p', '480p', '720p', '1080p', '1440p', '4K'];

    private const HLS = "#EXTM3U\n"
        . "#EXT-X-STREAM-INF:BANDWIDTH=2800000,RESOLUTION=1280x720\n"
        . "/api/stream/abc/media.m3u8?tier=720p\n"
        . "#EXT-X-STREAM-INF:BANDWIDTH=20000000,RESOLUTION=3840x2160\n"
        . "/api/stream/abc/media.m3u8?tier=4K\n";

    private const DASH = '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"><Period><AdaptationSet contentType="video">'
        . '<Representation id="720p" bandwidth="2800000"><BaseURL>a</BaseURL></Representation>'
        . '<Representation id="4K" bandwidth="20000000"><BaseURL>b</BaseURL></Representation>'
        . '</AdaptationSet><AdaptationSet contentType="audio"><Representation id="audio" codecs="mp4a.40.2"/></AdaptationSet></Period></MPD>';

    public function testManifestsKeepOnlyAllowedTiers(): void
    {
        $videoId = Uuid::generate();
        $renditions = [['jobId' => (new PublicId())->toString(), 'generation' => 3]];
        $inner = $this->createMock(TranscodeStreamingPortInterface::class);
        $inner->expects(self::once())->method('getMasterManifest')->with($videoId, $renditions, 2000000000)->willReturn(self::HLS);
        $inner->expects(self::once())->method('getDashManifest')->with($videoId, $renditions, 2000000000)->willReturn(self::DASH);
        $decorator = $this->decorator($inner, restricted: true);

        self::assertSame(
            "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=2800000,RESOLUTION=1280x720\n/api/stream/abc/media.m3u8?tier=720p\n",
            $decorator->getMasterManifest($videoId, $renditions, 2000000000),
        );
        $manifest = $decorator->getDashManifest($videoId, $renditions, 2000000000);
        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($manifest));
        $xpath = new \DOMXPath($xml);
        $xpath->registerNamespace('mpd', 'urn:mpeg:dash:schema:mpd:2011');
        self::assertSame(1, $xpath->query('//mpd:AdaptationSet[@contentType="video"]/mpd:Representation[@id="720p"]')->length);
        self::assertSame(0, $xpath->query('//mpd:Representation[@id="4K"]')->length);
        self::assertSame(1, $xpath->query('//mpd:AdaptationSet[@contentType="audio"]/mpd:Representation[@id="audio"]')->length);
    }

    public function testDashWithoutAllowedVideoTiersDoesNotExposeAudioOnlyPlayback(): void
    {
        $inner = $this->createStub(TranscodeStreamingPortInterface::class);
        $inner->method('getDashManifest')->willReturn(
            '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"><Period>'
            . '<AdaptationSet contentType="video"><Representation id="1080p"/><Representation id="4K"/></AdaptationSet>'
            . '<AdaptationSet contentType="audio"><Representation id="audio" codecs="mp4a.40.2"/></AdaptationSet>'
            . '</Period></MPD>',
        );
        $allowedTiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $allowedTiers->method('allowedTierNames')->willReturn(['720p']);
        $decorator = new QualityFilteringStreamingDecorator($inner, $allowedTiers, $this->ladder(self::THROUGH_4K), new NullLogger());

        $manifest = $decorator->getDashManifest(Uuid::generate(), [['jobId' => (new PublicId())->toString(), 'generation' => 3]], 2000000000);

        self::assertStringNotContainsString('<Representation', $manifest);
        self::assertStringNotContainsString('<AdaptationSet', $manifest);
    }

    public function testSoleAdmittedRenditionSurvivesCapacityFiltering(): void
    {
        $hls = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=20000000,RESOLUTION=3840x2160\n/api/stream/abc/media.m3u8?tier=4K\n";
        $dash = '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"><Period>'
            . '<AdaptationSet contentType="video"><Representation id="4K"/></AdaptationSet>'
            . '<AdaptationSet contentType="audio"><Representation id="audio"/></AdaptationSet>'
            . '</Period></MPD>';
        $inner = $this->createStub(TranscodeStreamingPortInterface::class);
        $inner->method('getMasterManifest')->willReturn($hls);
        $inner->method('getDashManifest')->willReturn($dash);
        $tiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $tiers->method('allowedTierNames')->willReturn([]);
        $decorator = new QualityFilteringStreamingDecorator($inner, $tiers, $this->ladder(self::THROUGH_4K), new NullLogger());
        $renditions = [['jobId' => (new PublicId())->toString(), 'generation' => 3]];
        $video = Uuid::generate();

        self::assertSame($hls, $decorator->getMasterManifest($video, $renditions, 2000000000));
        self::assertSame($dash, $decorator->getDashManifest($video, $renditions, 2000000000));
        self::assertStringNotContainsString('#EXT-X-STREAM-INF:', $decorator->getMasterManifest($video, [], 2000000000));
        self::assertStringNotContainsString('<Representation', $decorator->getDashManifest($video, [], 2000000000));
    }

    public function testManifestsAreUnchangedWhenEveryTierIsAllowed(): void
    {
        $inner = $this->createStub(TranscodeStreamingPortInterface::class);
        $inner->method('getMasterManifest')->willReturn(self::HLS);
        $inner->method('getDashManifest')->willReturn(self::DASH);
        $decorator = $this->decorator($inner, restricted: false);

        self::assertSame(self::HLS, $decorator->getMasterManifest(Uuid::generate(), [['jobId' => (new PublicId())->toString(), 'generation' => 3]], 2000000000));
        self::assertXmlStringEqualsXmlString(self::DASH, $decorator->getDashManifest(Uuid::generate(), [['jobId' => (new PublicId())->toString(), 'generation' => 3]], 2000000000));
    }

    public function testStreamReadsPassThroughUnchanged(): void
    {
        $jobId = new PublicId();
        $inner = $this->createMock(TranscodeStreamingPortInterface::class);
        $inner->expects(self::once())->method('getMediaManifest')->with($jobId, MediaTrack::Audio, 3, 2000000000)->willReturn('media');
        $inner->expects(self::once())->method('getSegment')->with($jobId, MediaTrack::Video, 3, 3)->willReturn('segment');
        $inner->expects(self::once())->method('getSubtitleManifest')->with($jobId, 'en', 3, 2000000000)->willReturn('subtitles');
        $decorator = $this->decorator($inner, restricted: true);

        self::assertSame('media', $decorator->getMediaManifest($jobId, MediaTrack::Audio, 3, 2000000000));
        self::assertSame('segment', $decorator->getSegment($jobId, MediaTrack::Video, 3, 3));
        self::assertSame('subtitles', $decorator->getSubtitleManifest($jobId, 'en', 3, 2000000000));
    }

    public function testAWorkerWhoseEncoderStopsBelowTheLadderTopStillAllowsEveryTierItEncodes(): void
    {
        $hls = self::HLS . "#EXT-X-STREAM-INF:BANDWIDTH=1\n/api/stream/abc/media.m3u8?tier=copy\n";
        $inner = $this->createStub(TranscodeStreamingPortInterface::class);
        $inner->method('getMasterManifest')->willReturn($hls);
        $allowedTiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $allowedTiers->method('allowedTierNames')->willReturn([...self::THROUGH_4K, '6K', '8K']);
        $decorator = new QualityFilteringStreamingDecorator($inner, $allowedTiers, $this->ladder([...self::THROUGH_4K, '6K', '8K']), new NullLogger());

        self::assertSame($hls, $decorator->getMasterManifest(Uuid::generate(), [['jobId' => (new PublicId())->toString(), 'generation' => 3]], 2000000000));
    }

    /** @param list<string> $names */
    private function ladder(array $names): QualityLadderPortInterface
    {
        $ladder = $this->createStub(QualityLadderPortInterface::class);
        $ladder->method('defaultTierNames')->willReturn($names);

        return $ladder;
    }

    private function decorator(TranscodeStreamingPortInterface $inner, bool $restricted): QualityFilteringStreamingDecorator
    {
        $allowedTiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $allowedTiers->method('allowedTierNames')->willReturn($restricted
            ? ['360p', '480p', '720p', '1080p', '1440p']
            : self::THROUGH_4K);

        return new QualityFilteringStreamingDecorator($inner, $allowedTiers, $this->ladder(self::THROUGH_4K), new NullLogger());
    }
}
