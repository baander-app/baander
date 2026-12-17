<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use DateTimeImmutable;
use Symfony\Component\Filesystem\Filesystem;

final class DownloadChoicesTest extends TestCase
{
    use SetsUpGuests;

    private const string URI = '/api/downloads/choices';

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::getContainer()->set(OfflineEncodeInterface::class, new class implements OfflineEncodeInterface {
            public function qualifiedDownloadEncoders(): QualifiedDownloadEncoders
            {
                $everyMode = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

                return new QualifiedDownloadEncoders(str_repeat('a', 32), [
                    new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => $everyMode]),
                    new DownloadEncoder('libx265', 'hevc', HardwareAccelerator::None, '', [8 => $everyMode, 10 => $everyMode]),
                    new DownloadEncoder('libsvtav1', 'av1', HardwareAccelerator::None, '', [8 => $everyMode, 10 => $everyMode]),
                ]);
            }

            public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int
            {
                throw new \LogicException('The choices encode nothing.');
            }
        });
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directories);
        parent::tearDown();
    }

    public function testADeviceWithoutAv1IsToldItCannotPlayAv1AndSeesEveryOtherChoice(): void
    {
        $library = $this->library();
        $video = $this->video($library, audio: [['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'title' => 'Surround', 'isDefault' => true]], subtitles: [
            ['index' => 2, 'language' => 'eng', 'codec' => 'subrip'],
            ['index' => 3, 'language' => 'dan', 'codec' => 'hdmv_pgs_subtitle'],
        ]);

        $choices = $this->choices($this->viewer($library), $video, ['videoCodecs' => ['h264', 'hevc']]);

        self::assertSame($video->getPublicId()->toString(), $choices['video']);
        self::assertSame(['available' => false, 'reason' => 'device_cannot_decode'], $this->option($this->codec($choices, 'av1')));
        self::assertSame(['available' => true, 'reason' => null], $this->option($this->codec($choices, 'hevc')));
        self::assertSame(
            [['mode' => 'quality', 'available' => true, 'reason' => null], ['mode' => 'bitrate', 'available' => true, 'reason' => null], ['mode' => 'size', 'available' => true, 'reason' => null]],
            $this->codec($choices, 'h264')['rateModes'],
        );
        self::assertSame(['id' => 'source', 'width' => 1920, 'height' => 1080, 'available' => true, 'reason' => null], $this->resolution($choices, 'source'));
        self::assertSame('above_source', $this->resolution($choices, '1440p')['reason']);
        self::assertTrue($this->resolution($choices, '1080p')['available']);
        self::assertSame(['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'title' => 'Surround', 'default' => true, 'action' => 'convert'], $choices['audioTracks'][0]);
        self::assertSame([['s2', 'soft', null], ['s3', 'burn_in', 'image_subtitle']], array_map(
            static fn (array $track): array => [$track['key'], $track['delivery'], $track['reason']],
            $choices['subtitleTracks'],
        ));
        self::assertSame(['available' => false, 'reason' => 'device_cannot_decode'], $choices['original']);
    }

    public function testAnMkvWhoseVideoTheDevicePlaysButWhoseDtsAudioItDoesNotIsNotOfferedAsItsOriginal(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, audio: [['streamIndex' => 1, 'codec' => 'dts', 'channels' => 6, 'language' => 'eng', 'title' => '', 'isDefault' => true]]);

        $withoutDts = $this->choices($member, $video, ['containers' => ['matroska', 'mp4'], 'audioCodecs' => ['aac', 'ac3']]);
        $withDts = $this->choices($member, $video, ['containers' => ['matroska', 'mp4'], 'audioCodecs' => ['aac', 'ac3', 'dts']]);

        self::assertSame(['available' => false, 'reason' => 'device_cannot_decode'], $withoutDts['original']);
        self::assertSame(['available' => true, 'reason' => null], $withDts['original']);
        self::assertSame('convert', $withDts['audioTracks'][0]['action']);
    }

    public function testAnHdrSourceKeepsHdrOnHevcAndAv1ForAMain10PqDeviceWithAnHdrDisplayAndNeverOnH264(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, width: 3840, height: 2160, videoCodec: 'hevc', pixFmt: 'yuv420p10le', transfer: 'smpte2084');
        $hdrDevice = ['tenBitVideoCodecs' => ['hevc', 'av1'], 'pqVideoCodecs' => ['hevc', 'av1'], 'hdrDisplay' => true];

        $onAnHdrDisplay = $this->choices($member, $video, $hdrDevice);
        $onAnSdrDisplay = $this->choices($member, $video, [...$hdrDevice, 'hdrDisplay' => false]);

        self::assertSame(['available' => true, 'reason' => null], $this->option($this->codec($onAnHdrDisplay, 'hevc')['hdr']));
        self::assertSame(['available' => true, 'reason' => null], $this->option($this->codec($onAnHdrDisplay, 'av1')['hdr']));
        self::assertSame(['available' => false, 'reason' => 'server_cannot_encode'], $this->option($this->codec($onAnHdrDisplay, 'h264')['hdr']));
        self::assertSame(['available' => false, 'reason' => 'device_cannot_decode'], $this->option($this->codec($onAnSdrDisplay, 'hevc')['hdr']));
        self::assertSame(['available' => true, 'reason' => null], $this->option($this->codec($onAnSdrDisplay, 'hevc')));
    }

    public function testAMemberASuperAdminCapsAt720pSees1080pWithTheCap(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $this->setUserSetting($member, 'download.max_quality', '720p');

        $choices = $this->choices($member, $video);

        self::assertTrue($this->resolution($choices, '720p')['available']);
        self::assertSame('user_cap', $this->resolution($choices, '1080p')['reason']);
        self::assertSame('user_cap', $this->resolution($choices, 'source')['reason']);
    }

    public function testWithNoDownloadSlotsTheAnswerOffersTheOriginalOnly(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.slots' => 0]]);
        $this->assertJsonResponse($response, 200);

        $choices = $this->choices($member, $video);

        self::assertSame(['available' => true, 'reason' => null], $choices['original']);
        self::assertSame(['no_download_slots'], $this->convertedReasons($choices));
    }

    public function testAMemberWhoseDownloadsAreOffIsToldWhyForEveryChoice(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $this->setUserSetting($member, 'download.allowed', false);

        $choices = $this->choices($member, $video);

        self::assertSame(['available' => false, 'reason' => 'downloads_disabled'], $choices['original']);
        self::assertSame(['downloads_disabled'], $this->convertedReasons($choices));
    }

    public function testAGuestIsRefusedAlthoughTheirLibraryHoldsTheVideo(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $guest = $this->createGuest(GuestAccountExpiry::Never, [$library->getSlug()])->user;

        $response = $this->authenticatedRequest('POST', self::URI, $guest, $this->body($video));

        self::assertSame('guest_account', $this->assertJsonResponse($response, 403, 'error')['error']['details']['reason']);
    }

    public function testAVideoOutsideTheMembersLibrariesIsNotFound(): void
    {
        $video = $this->video($this->library());

        $response = $this->authenticatedRequest('POST', self::URI, $this->viewer($this->library()), $this->body($video));

        $this->assertJsonResponse($response, 404, 'error');
    }

    public function testADelegatedTokenReachesTheChoicesWithTheLibraryScopeOnly(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);

        $withLibrary = $this->delegatedRequest('POST', self::URI, $member, ['library'], $this->body($video));
        $withProfile = $this->delegatedRequest('POST', self::URI, $member, ['profile'], $this->body($video));

        $this->assertJsonResponse($withLibrary, 200, 'data');
        self::assertSame(403, $withProfile->getStatusCode(), (string) $withProfile->getContent());
    }

    public function testCapabilitiesOutsideTheirBoundsAreRefused(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);

        $noContainer = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['containers' => []]));
        $notCanonical = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['videoCodecs' => ['H.264 High']]));
        $unknownScreen = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, ['screenClass' => 'watch']));

        self::assertSame(422, $noContainer->getStatusCode(), (string) $noContainer->getContent());
        self::assertSame(400, $notCanonical->getStatusCode(), (string) $notCanonical->getContent());
        self::assertSame(422, $unknownScreen->getStatusCode(), (string) $unknownScreen->getContent());
    }

    /**
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private function choices(User $member, VideoEntity $video, array $device = []): array
    {
        $response = $this->authenticatedRequest('POST', self::URI, $member, $this->body($video, $device));

        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private function body(VideoEntity $video, array $device = []): array
    {
        return [
            'video' => $video->getPublicId()->toString(),
            'device' => [
                'containers' => ['mp4'],
                'videoCodecs' => ['h264', 'hevc', 'av1'],
                'audioCodecs' => ['aac'],
                'screenClass' => 'desktop',
                ...$device,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $choices
     * @return list<?string>
     */
    private function convertedReasons(array $choices): array
    {
        $reasons = array_column($choices['resolutions'], 'reason');
        foreach ($choices['codecs'] as $codec) {
            $reasons = [
                ...$reasons,
                $codec['reason'],
                ...array_column($codec['rateModes'], 'reason'),
                $codec['hdr']['reason'],
                ...array_column($codec['hdr']['rateModes'], 'reason'),
            ];
        }

        return array_values(array_unique($reasons));
    }

    /**
     * @param array<string, mixed> $choices
     * @return array<string, mixed>
     */
    private function codec(array $choices, string $codec): array
    {
        return array_find($choices['codecs'], static fn (array $choice): bool => $choice['codec'] === $codec)
            ?? self::fail(sprintf('No codec "%s" is listed.', $codec));
    }

    /**
     * @param array<string, mixed> $choices
     * @return array<string, mixed>
     */
    private function resolution(array $choices, string $id): array
    {
        return array_find($choices['resolutions'], static fn (array $resolution): bool => $resolution['id'] === $id)
            ?? self::fail(sprintf('No resolution "%s" is listed.', $id));
    }

    /**
     * @param array<string, mixed> $choice
     * @return array{available: mixed, reason: mixed}
     */
    private function option(array $choice): array
    {
        return ['available' => $choice['available'], 'reason' => $choice['reason']];
    }

    private function setUserSetting(User $member, string $key, mixed $value): void
    {
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/' . $key;
        $response = $this->authenticatedRequest('PUT', $uri, $this->createSuperAdminUser(), ['value' => $value]);

        $this->assertJsonResponse($response, 200);
    }

    private function library(): LibraryEntity
    {
        $directory = sys_get_temp_dir() . '/baander-download-choices-' . (random_bytes(6) |> bin2hex(...));
        mkdir($directory, 0700, true);
        $this->directories[] = $directory;
        $library = new LibraryEntity('Downloads', 'downloads-' . (random_bytes(8) |> bin2hex(...)), $directory, 'movie', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();

        return $library;
    }

    private function viewer(LibraryEntity $library): User
    {
        $user = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());

        return $user;
    }

    /**
     * @param list<array<string, mixed>> $audio
     * @param list<array<string, mixed>> $subtitles
     */
    private function video(
        LibraryEntity $library,
        string $filename = 'film.mkv',
        string $containerFormat = 'matroska,webm',
        int $width = 1920,
        int $height = 1080,
        string $videoCodec = 'h264',
        string $pixFmt = 'yuv420p',
        string $transfer = 'bt709',
        array $audio = [['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'Stereo', 'isDefault' => true]],
        array $subtitles = [],
    ): VideoEntity {
        $relativePath = (random_bytes(4) |> bin2hex(...)) . '-' . $filename;
        $path = $library->getPath() . '/' . $relativePath;
        file_put_contents($path, random_bytes(4096));
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(1500);
        $video->setWidth($width);
        $video->setHeight($height);
        $video->setProbe([
            'containerFormat' => $containerFormat,
            'videoCodec' => $videoCodec,
            'videoStreamIndex' => 0,
            'width' => $width,
            'height' => $height,
            'duration' => 1500.0,
            'pixFmt' => $pixFmt,
            'colorSpace' => ['primaries' => $transfer === 'bt709' ? 'bt709' : 'bt2020', 'transfer' => $transfer, 'matrix' => $transfer === 'bt709' ? 'bt709' : 'bt2020nc'],
            'audioStreams' => $audio,
            'subtitleStreams' => $subtitles,
        ]);
        $movie = new MovieEntity(new PublicId(), $library, 'Download test film');
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, 4096, pathinfo($filename, PATHINFO_EXTENSION), time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return $video;
    }
}
