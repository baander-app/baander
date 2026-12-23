<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a request may choose of a video, what of it is stored, and what the encode is given.
 */
final class DownloadSelectionTest extends TestCase
{
    use DownloadSources;

    private const array AUDIO = [
        ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'bitrate' => 640_000, 'language' => 'eng', 'title' => 'Stereo', 'isDefault' => true],
        ['streamIndex' => 2, 'codec' => 'dts', 'channels' => 6, 'bitrate' => 1_509_000, 'language' => 'dan', 'title' => 'Surround', 'isDefault' => false],
    ];

    private const array SUBTITLES = [
        ['index' => 3, 'language' => 'eng', 'codec' => 'subrip'],
        ['index' => 4, 'language' => 'dan', 'codec' => 'subrip'],
        ['index' => 5, 'language' => 'eng', 'codec' => 'hdmv_pgs_subtitle'],
    ];

    private StubOfflineEncode $encode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->encode = new StubOfflineEncode();
        self::getContainer()->set(OfflineEncodeInterface::class, $this->encode);
        self::getContainer()->set(DownloadStorageSpaceInterface::class, new StubDownloadStorageSpace());
    }

    public function testTheChosenTracksAreStoredWithTheAudioTheChoicesCopyAndReachTheEncode(): void
    {
        [$member, $video, $device] = $this->filmWithTracks();

        $created = $this->create($member, $video, $device, ['audioStreams' => [2, 1], 'subtitles' => ['s4', 's3'], 'burnInSubtitle' => 's5']);
        $this->work();

        self::assertSame([[2, 1], ['s4', 's3'], 's5'], [$created['selection']['audioStreams'], $created['selection']['subtitles'], $created['selection']['burnInSubtitle']]);
        self::assertArrayNotHasKey('copiedAudioStreams', $created['selection']);
        self::assertSame([1], $this->stored('offline_downloads', 'selection')['copiedAudioStreams']);
        $encode = $this->encode->encoded[0];
        self::assertSame([[2, 1], [1], ['s4', 's3'], 's5'], [$encode->audioStreams, $encode->copiedAudioStreams, $encode->subtitles, $encode->burnInSubtitle]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function impossibleSubtitles(): iterable
    {
        yield 'a track the video does not have' => [['subtitles' => ['s9']]];
        yield 'a track of a video beside it' => [['burnInSubtitle' => 'x0a1b2c3d']];
        yield 'an image track as a soft one' => [['subtitles' => ['s5']]];
        yield 'one track twice' => [['subtitles' => ['s3', 's3']]];
        yield 'one track both soft and burned in' => [['subtitles' => ['s3'], 'burnInSubtitle' => 's3']];
    }

    /** @param array<string, mixed> $selection */
    #[DataProvider('impossibleSubtitles')]
    public function testSubtitlesTheChoicesDoNotDeliverThatWayAreRefused(array $selection): void
    {
        [$member, $video, $device] = $this->filmWithTracks();

        $refused = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device, $selection));

        $this->assertJsonResponse($refused, 400, 'error');
    }

    public function testAnEstimateOfOneSelectionIsAnotherWhenItsAudioIsCopiedAndTheSameWhenOnlyItsSubtitlesDiffer(): void
    {
        [$member, $video, $device] = $this->filmWithTracks();
        $level = ['rateMode' => 'quality', 'rateValue' => 3, 'audioStreams' => [2]];
        $converted = $this->assertJsonResponse($this->estimate($member, $video, $device, $level), 202, 'data')['data'];
        self::assertSame([], $this->stored('download_estimates', 'request')['selection']['copiedAudioStreams']);
        $this->work();

        $withSubtitles = $this->assertJsonResponse($this->estimate($member, $video, $device, [...$level, 'subtitles' => ['s3'], 'burnInSubtitle' => 's5']), 200, 'data')['data'];
        $converting = $this->assertJsonResponse($this->estimate($member, $video, $device, [...$level, 'audioStreams' => [1]]), 202, 'data')['data'];
        $this->work();

        self::assertSame($converted['id'], $withSubtitles['id'], 'The samples show no subtitles.');
        self::assertNotSame($converted['id'], $converting['id']);
        self::assertSame([[], [1]], [$this->encode->measured[0]->copiedAudioStreams, $this->encode->measured[1]->copiedAudioStreams]);
    }

    public function testARateTheAudioAloneTakesIsRefusedByADownloadAnEstimateAndAPresetsStart(): void
    {
        [$member, $video, $device] = $this->filmWithTracks();
        // The copied track keeps its 640 kbit/s, which are 120 MB of the film's 1,500 seconds.
        $tooSmall = ['rateMode' => 'size', 'rateValue' => 120_000_000];
        $tooSlow = ['rateMode' => 'bitrate', 'rateValue' => 640_000];

        $refused = [
            $this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device, $tooSmall)),
            $this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device, $tooSlow)),
            $this->estimate($member, $video, $device, $tooSmall),
        ];
        $preset = $this->preset($member, $device, $tooSlow);
        $started = $this->authenticatedRequest('POST', '/api/downloads', $member, [...array_diff_key($this->requestBody($video, $device), ['selection' => true]), 'presetId' => $this->assertJsonResponse($preset, 201, 'data')['data']['id']]);

        self::assertSame(['rate_too_low', 'rate_too_low', 'rate_too_low'], array_map(fn (Response $response): string => $this->reason($response, 422), $refused));
        self::assertSame('rate_too_low', $this->reason($started, 409));
        $this->create($member, $video, $device, [...$tooSmall, 'rateValue' => 130_000_000]);
    }

    public function testARateBeyondItsModesHighestIsRefusedInASelectionAndAPreset(): void
    {
        [$member, $video, $device] = $this->filmWithTracks();

        foreach ([['rateMode' => 'quality', 'rateValue' => 6], ['rateMode' => 'bitrate', 'rateValue' => 1_000_000_001], ['rateMode' => 'size', 'rateValue' => 1024 ** 4 + 1]] as $rate) {
            $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device, $rate)), 400, 'error');
            $this->assertJsonResponse($this->estimate($member, $video, $device, $rate), 400, 'error');
            $this->assertJsonResponse($this->preset($member, $device, $rate), 400, 'error');
        }
    }

    public function testAVideoWithoutAudioIsDownloadedWithoutAudioAndOneWithAudioIsNot(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $silent = $this->video($library, audio: []);

        $created = $this->create($member, $silent, $device, ['audioStreams' => []]);
        $this->work();
        $withoutItsAudio = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($this->video($library), $device, ['audioStreams' => []]));

        self::assertSame([], $created['selection']['audioStreams']);
        self::assertSame('ready', $this->show($member, $created['id'])['state']);
        self::assertSame([], $this->encode->encoded[0]->audioStreams);
        $this->assertJsonResponse($withoutItsAudio, 400, 'error');
    }

    public function testABitrateIsNotOfferedForAVideoOfUnknownLength(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $video = $this->video($library, duration: null);

        $choices = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/choices', $member, ['video' => $video->getPublicId()->toString(), 'device' => self::capabilities()]), 200, 'data')['data'];
        $bitrate = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device));

        self::assertSame(
            ['quality' => null, 'bitrate' => 'duration_unknown', 'size' => null],
            array_column($choices['codecs'][0]['rateModes'], 'reason', 'mode'),
        );
        self::assertSame('duration_unknown', $this->reason($bitrate, 422));
        self::assertSame('queued', $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000])['state']);
    }

    /** @return array{User, VideoEntity, PublicId} */
    private function filmWithTracks(): array
    {
        $library = $this->library();
        $member = $this->viewer($library);

        return [$member, $this->video($library, audio: self::AUDIO, subtitles: self::SUBTITLES), $this->device($member)];
    }

    /** @param array<string, mixed> $selection */
    private function estimate(User $member, VideoEntity $video, PublicId $device, array $selection): Response
    {
        return $this->authenticatedRequest('POST', '/api/downloads/estimates', $member, array_diff_key($this->requestBody($video, $device, $selection), ['requestId' => true, 'deviceId' => true]));
    }

    /** @param array<string, mixed> $rate */
    private function preset(User $member, PublicId $device, array $rate): Response
    {
        return $this->authenticatedRequest('POST', '/api/devices/' . $device->toString() . '/download-presets', $member, [
            'name' => 'Preset ' . implode(' ', $rate),
            'choices' => ['resolution' => 'source', 'videoCodec' => 'h264', 'audioLanguages' => ['eng'], ...$rate],
        ]);
    }

    private function reason(Response $response, int $status): string
    {
        return $this->assertJsonResponse($response, $status, 'error')['error']['details']['reason'];
    }

    /** @return array<string, mixed> the JSON column of the table's only row */
    private function stored(string $table, string $column): array
    {
        return json_decode((string) $this->entityManager->getConnection()->fetchOne('SELECT ' . $column . ' FROM ' . $table), true, flags: JSON_THROW_ON_ERROR);
    }
}
