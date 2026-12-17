<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\EncodePresentationAdapter;
use PHPUnit\Framework\TestCase;

final class EncodePresentationAdapterTest extends TestCase
{
    private string $snapshotPath;

    protected function setUp(): void
    {
        $this->snapshotPath = sys_get_temp_dir() . '/encode-presentation-' . (random_bytes(8) |> bin2hex(...)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->snapshotPath)) {
            unlink($this->snapshotPath);
        }
    }

    public function testClientIdentityAndWorkerObservationDoNotChangeContentIdentity(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker-one');
        $adapter = $this->adapter($video, $snapshots);
        $command = fn(string $requestId) => new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            requestId: $requestId,
        );
        $first = $adapter->select($command('client-one'));
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker-two');
        self::assertSame($first->canonicalKey(), $adapter->select($command('client-two'))->canonicalKey());
        $snapshots->publish(EncoderProfile::software('libx264'), 1.0, 'worker-two');
        self::assertNotSame($first->canonicalKey(), $adapter->select($command('client-two'))->canonicalKey());
    }

    public function testAHardwareWorkersBitrateMultiplierReachesThePresentationIdentity(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $command = new CreateTranscodeSessionCommand(Uuid::generate(), $video->getId(), QualityTier::p720(), AudioProfile::streamingStereo());
        $select = function (float $multiplier) use ($snapshots, $video, $command): string {
            $snapshots->publish(EncoderProfile::fromEncoderName('hevc_nvenc'), $multiplier, 'worker');
            return $this->adapter($video, $snapshots)->select($command)->canonicalKey();
        };

        self::assertNotSame($select(1.0), $select(1.5), 'The scaled rates are an encoding input');
    }

    public function testUnavailableAudioSelectionIsRejectedBeforeAdmission(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker');
        $command = new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            audioStreamIndex: 0,
        );
        $this->expectException(InvalidInputException::class);
        $this->adapter($video, $snapshots)->select($command);
    }

    public function testMissingWorkerObservationRejectsUnverifiablePresentation(): void
    {
        $video = $this->video();
        $adapter = $this->adapter($video, new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath));
        $this->expectException(TranscodeStartupUnavailableException::class);
        $adapter->select(new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
        ));
    }

    public function testAFrameLargerThanTheWorkersEncoderTakesIsRefusedBeforeAdmission(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::fromEncoderName('hevc_nvenc')->withMaxFrame(8192, 4320), 1.0, 'worker');
        $start = static fn(string $tier): CreateTranscodeSessionCommand => new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::fromString($tier),
            AudioProfile::streamingStereo(),
        );

        self::assertSame('encode', $this->adapter($video, $snapshots)->select($start('8K'))->mode);
        $this->expectException(TranscodeStartupUnavailableException::class);
        $this->adapter($video, $snapshots)->select($start('10K'));
    }

    public function testMissingScanMetadataRejectsUnverifiablePresentation(): void
    {
        $video = Video::create('/media/source.mkv', 'source-hash');
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker');
        $this->expectException(TranscodeStartupUnavailableException::class);
        $this->adapter($video, $snapshots)->select(new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
        ));
    }

    public function testASourceThatNoLongerResolvesInsideItsLibraryIsRefusedBeforeAdmission(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker');
        $this->expectExceptionObject(new ConflictException('Playback media is unavailable.'));

        $this->adapter($video, $snapshots, contained: false)->select(new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
        ));
    }

    public function testADiscTitleIsIdentifiedByItsSourceRevisionAndTitleAndNotByTheStoredVideoHash(): void
    {
        $video = $this->video();
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->snapshotPath);
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker');
        $command = new CreateTranscodeSessionCommand(
            Uuid::generate(),
            $video->getId(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
        );
        $title = new DiscTitle(DiscFormat::Dvd, 2);
        $revision = str_repeat('a', 32);

        $selection = $this->adapter($video, $snapshots, hash: $revision, title: $title)->select($command);

        self::assertSame($revision, $selection->sourceHash);
        $changedRevision = $this->adapter($video, $snapshots, hash: str_repeat('b', 32), title: $title)->select($command);
        self::assertSame(str_repeat('b', 32), $changedRevision->sourceHash);
        self::assertNotSame($selection->canonicalKey(), $changedRevision->canonicalKey());
        $otherTitle = $this->adapter($video, $snapshots, hash: $revision, title: new DiscTitle(DiscFormat::Dvd, 3))->select($command);
        self::assertNotSame($selection->encodingFingerprint, $otherTitle->encodingFingerprint);
    }

    /** @param ?string $hash the source identity the metadata reports, the stored video hash when null */
    private function adapter(
        Video $video,
        WorkerEncoderCapabilitiesSnapshotStore $snapshots,
        bool $contained = true,
        ?string $hash = null,
        ?DiscTitle $title = null,
    ): EncodePresentationAdapter {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('findByUuid')->willReturn($video);
        $videos->method('getSourceMetadata')->willReturnCallback(
            static fn(PublicId $publicId, LibraryReadScope $scope): ?VideoSourceMetadata => $contained && $scope->isUnrestricted()
                ? new VideoSourceMetadata($video->getId(), $publicId->toString(), $video->getPath(), basename($video->getPath()), 1,
                    'video/x-matroska', $hash ?? $video->getHash(), 'matroska,webm', 'h264', 3, [], 1920, 1080, 24.0, 12.0,
                    discTitle: $title)
                : null,
        );
        return new EncodePresentationAdapter($videos, $snapshots, new MediaExecutionPolicy(new DeploymentProfile()));
    }

    private function video(): Video
    {
        $video = Video::create('/media/source.mkv', 'source-hash');
        $video->updateProbe(VideoProbeResult::fromProbeOutput(['streams' => [
            [
                'codec_type' => 'video',
                'index' => 3,
                'codec_name' => 'h264',
                'width' => 1920,
                'height' => 1080,
                'avg_frame_rate' => '24/1',
            ],
            [
                'codec_type' => 'audio',
                'index' => 7,
                'codec_name' => 'aac',
                'channels' => 2,
                'sample_rate' => 48000,
                'disposition' => ['default' => 1],
            ],
        ], 'format' => ['duration' => '12']])->jsonSerialize());
        return $video;
    }
}
