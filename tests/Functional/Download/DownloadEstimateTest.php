<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\Port\OfflineEncodeInterface;

/**
 * The estimate routes over the real choices, queue and work source. The media worker's measurement
 * is a stand-in that answers each request with its model, so the tests read which model the screen
 * class chose.
 */
final class DownloadEstimateTest extends TestCase
{
    use DownloadSources;

    private const string URI = '/api/downloads/estimates';

    private StubOfflineEncode $encode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->encode = new StubOfflineEncode(['h264', 'hevc']);
        self::getContainer()->set(OfflineEncodeInterface::class, $this->encode);
    }

    public function testTheBitrateAndSizeModesAnswerAComputedSizeAtOnceWithNoScore(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);

        $bitrate = $this->estimate($member, $video, ['rateMode' => 'bitrate', 'rateValue' => 4_000_000], expect: 200);
        $size = $this->estimate($member, $video, ['rateMode' => 'size', 'rateValue' => 700_000_000], expect: 200);

        self::assertSame(
            ['id' => null, 'state' => 'ready', 'estimatedBytes' => 750_000_000, 'quality' => null, 'queuePosition' => null, 'progressPercent' => 100, 'reason' => null],
            $bitrate,
            'Four megabits a second over the 1,500-second source.',
        );
        self::assertSame(700_000_000, $size['estimatedBytes']);
        self::assertSame([], $this->claimable(), 'A computed size takes no slot.');
    }

    public function testAQualityLevelWaitsForASlotThenCompletesWithTheModelOfTheScreenClass(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);

        $response = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['rateMode' => 'quality', 'rateValue' => 3]));
        $desktop = $this->assertJsonResponse($response, 202, 'data')['data'];
        $tablet = $this->estimate($member, $video, ['rateMode' => 'quality', 'rateValue' => 3], ['screenClass' => 'tablet'], expect: 202);

        self::assertSame(['queued', null, 1, 0], [$desktop['state'], $desktop['estimatedBytes'], $desktop['queuePosition'], $desktop['progressPercent']]);
        self::assertSame('/api/downloads/estimates/' . $desktop['id'], $response->headers->get('Location'));
        $replaced = $this->show($member, $desktop['id']);
        self::assertSame(['cancelled', 'member'], [$replaced['state'], $replaced['reason']], 'The tablet\'s request replaced the pending one.');
        $desktop = $this->estimate($member, $video, ['rateMode' => 'quality', 'rateValue' => 3], expect: 202);
        self::assertSame(['queued', 1], [$desktop['state'], $desktop['queuePosition']], 'A repeat of a replaced request waits again.');
        self::assertSame('cancelled', $this->show($member, $tablet['id'])['state']);

        $this->work();

        $ready = $this->show($member, $desktop['id']);
        self::assertSame(['ready', 612_345_678, 100, null], [$ready['state'], $ready['estimatedBytes'], $ready['progressPercent'], $ready['queuePosition']]);
        self::assertSame(['model' => 'vmaf_v1.0.16_3d0h', 'meanScore' => 94.25, 'lowScore' => 88.5, 'samples' => 10, 'basis' => 'sdr'], $ready['quality']);
        $this->estimate($member, $video, ['rateMode' => 'quality', 'rateValue' => 3], ['screenClass' => 'tablet'], expect: 202);
        $this->work();
        self::assertSame(['vmaf_v1.0.16_3d0h', 'vmaf_v1.0.16_5d0h'], array_map(static fn (OfflineEstimateRequest $request): string => $request->model->value, $this->encode->measured));
        self::assertSame([3, 'h264', 'source', [1]], [$this->encode->measured[0]->level, $this->encode->measured[0]->videoCodec, $this->encode->measured[0]->resolution, $this->encode->measured[0]->audioStreams]);
    }

    public function testARepeatOfAMeasuredSelectionAnswersItsResultAtOnceForAnyMember(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $first = $this->estimate($member, $video, ['rateMode' => 'quality', 'rateValue' => 4], expect: 202);
        $this->work();

        $repeat = $this->estimate($member, $video, ['rateMode' => 'quality', 'rateValue' => 4], expect: 200);
        $theirs = $this->estimate($this->viewer($library), $video, ['rateMode' => 'quality', 'rateValue' => 4], expect: 200);

        self::assertSame($first['id'], $repeat['id']);
        self::assertSame(['ready', 612_345_678], [$repeat['state'], $repeat['estimatedBytes']]);
        self::assertNotSame($first['id'], $theirs['id']);
        self::assertSame($repeat['quality'], $theirs['quality']);
        self::assertCount(1, $this->encode->measured, 'Neither repeat measured the samples again.');
    }

    public function testAnotherMembersEstimateIsNotFound(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $estimate = $this->estimate($this->viewer($library), $video, ['rateMode' => 'quality', 'rateValue' => 3], expect: 202);

        $response = $this->authenticatedRequest('GET', self::URI . '/' . $estimate['id'], $this->viewer($library));

        $this->assertJsonResponse($response, 404, 'error');
    }

    public function testASelectionTheChoicesDoNotOfferIsRefusedWithItsReason(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);

        $above = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['resolution' => '4K', 'rateMode' => 'quality', 'rateValue' => 3]));
        $undecoded = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['videoCodec' => 'hevc', 'rateMode' => 'quality', 'rateValue' => 3], ['videoCodecs' => ['h264']]));
        $noTrack = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['audioStreams' => [7], 'rateMode' => 'quality', 'rateValue' => 3]));
        $noLevel = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['rateMode' => 'quality', 'rateValue' => 6]));

        self::assertSame('above_source', $this->assertJsonResponse($above, 422, 'error')['error']['details']['reason']);
        self::assertSame('device_cannot_decode', $this->assertJsonResponse($undecoded, 422, 'error')['error']['details']['reason']);
        $this->assertJsonResponse($noTrack, 400, 'error');
        $this->assertJsonResponse($noLevel, 400, 'error');
        self::assertSame([], $this->claimable());
    }

    public function testADelegatedTokenReachesTheEstimatesWithTheLibraryScopeOnly(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $body = $this->body($video, ['rateMode' => 'quality', 'rateValue' => 3]);

        $created = $this->assertJsonResponse($this->delegatedRequest('POST', self::URI, $member, ['library'], $body), 202, 'data')['data'];
        $read = $this->delegatedRequest('GET', self::URI . '/' . $created['id'], $member, ['library']);
        $withProfile = $this->delegatedRequest('POST', self::URI, $member, ['profile'], $body);

        $this->assertJsonResponse($read, 200, 'data');
        self::assertSame(403, $withProfile->getStatusCode(), (string) $withProfile->getContent());
    }

    /**
     * @param array<string, mixed> $selection
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private function estimate(User $member, VideoEntity $video, array $selection, array $device = [], int $expect = 200): array
    {
        $response = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, $selection, $device));

        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return $this->assertJsonResponse($response, $expect, 'data')['data'];
    }

    /** @return array<string, mixed> */
    private function show(User $member, string $estimate): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . '/' . $estimate, $member), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $selection
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private function body(VideoEntity $video, array $selection, array $device = []): array
    {
        return [
            'video' => $video->getPublicId()->toString(),
            'device' => ['containers' => ['mp4'], 'videoCodecs' => ['h264', 'hevc'], 'audioCodecs' => ['aac'], 'screenClass' => 'desktop', ...$device],
            'selection' => ['resolution' => 'source', 'videoCodec' => 'h264', 'audioStreams' => [1], ...$selection],
        ];
    }
}
