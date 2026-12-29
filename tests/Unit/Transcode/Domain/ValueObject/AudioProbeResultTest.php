<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Domain\ValueObject;

use App\Transcode\Application\DTO\AudioProbeResult;
use PHPUnit\Framework\TestCase;

final class AudioProbeResultTest extends TestCase
{
    public function testSelectsDefaultAudioWithItsAbsoluteIndex(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2'], 'streams' => [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'mjpeg'],
            ['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 1],
            ['index' => 5, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000', 'bit_rate' => '128000', 'disposition' => ['default' => 1]],
        ]]);

        self::assertSame(5, $probe->streamIndex);
        self::assertSame('aac', $probe->codec);
        self::assertSame(2, $probe->channels);
        self::assertSame(48000, $probe->sampleRate);
        self::assertSame(128000, $probe->bitrate);
        self::assertSame('mov,mp4,m4a,3gp,3g2,mj2', $probe->containerFormat);
    }

    public function testUnknownTechnicalFieldsStayUnknown(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'aac', 'duration' => '20.5', 'start_time' => '3'], 'streams' => [
            ['index' => 3, 'codec_type' => 'audio', 'codec_name' => 'aac'],
        ]]);

        self::assertSame(3, $probe->streamIndex);
        self::assertNull($probe->channels);
        self::assertNull($probe->sampleRate);
        self::assertNull($probe->bitrate);
        self::assertNull($probe->duration);
    }

    public function testContainerTimingIsKeptBesideTheStreamDuration(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'aac', 'duration' => '20.5', 'start_time' => '3'], 'streams' => [
            ['index' => 3, 'codec_type' => 'audio', 'codec_name' => 'aac'],
        ]]);

        self::assertNull($probe->duration);
        self::assertSame(20.5, $probe->containerDuration);
        self::assertSame(3.0, $probe->containerStartTime);
        self::assertSame(17.5, $probe->length());
    }

    public function testLengthIsTheStreamDurationWhenTheStreamStatesOne(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'mp3', 'duration' => '180.0', 'start_time' => '0.025'], 'streams' => [
            ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3', 'duration' => '176.657'],
        ]]);

        self::assertSame(176.657, $probe->duration);
        self::assertSame(176.657, $probe->length());
    }

    public function testLengthIsTheContainerDurationMinusItsStartTimeWithoutAStreamDuration(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'matroska,webm', 'duration' => '200.5', 'start_time' => '0.025'], 'streams' => [
            ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'flac'],
        ]]);

        self::assertNull($probe->duration);
        self::assertEqualsWithDelta(200.475, $probe->length(), 1e-9);
    }

    public function testLengthIsTheContainerDurationWhenTheContainerStatesNoStartTime(): void
    {
        $probe = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'matroska,webm', 'duration' => '200.5'], 'streams' => [
            ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'flac'],
        ]]);

        self::assertNull($probe->containerStartTime);
        self::assertSame(200.5, $probe->length());
    }

    public function testLengthIsUnknownWithoutAPositiveDuration(): void
    {
        $withoutDurations = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'mp3', 'start_time' => '0.025'], 'streams' => [
            ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3'],
        ]]);
        $emptySpan = AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'matroska,webm', 'duration' => '1.0', 'start_time' => '1.0'], 'streams' => [
            ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'flac'],
        ]]);

        self::assertNull($withoutDurations->containerDuration);
        self::assertNull($withoutDurations->length());
        self::assertNull($emptySpan->length());
    }

    public function testChaptersAreInTheOrderOfTimeAndEndWithTheAudio(): void
    {
        $probe = AudioProbeResult::fromProbeOutput([
            'format' => ['format_name' => 'mp3', 'start_time' => '0.046'],
            'streams' => [['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3', 'duration' => '12.0']],
            'chapters' => [
                ['start_time' => '4.0', 'end_time' => '15.0', 'tags' => ['title' => 'Ferry']],
                ['start_time' => '0.0', 'end_time' => '4.0', 'tags' => ['title' => 'Harbour']],
            ],
        ]);

        self::assertSame([['start' => 0.0, 'end' => 4.0, 'title' => 'Harbour'], ['start' => 4.0, 'end' => 12.0, 'title' => 'Ferry']], $probe->chapters);
    }

    /** The encoder's delay that a length header names moves the first packet past zero. */
    public function testOnlyAnMp3ThatBeginsAtZeroHasAnEstimatedLength(): void
    {
        $probe = static fn (string $format, string $codec, string $start): AudioProbeResult => AudioProbeResult::fromProbeOutput([
            'format' => ['format_name' => $format, 'start_time' => $start],
            'streams' => [['index' => 0, 'codec_type' => 'audio', 'codec_name' => $codec, 'duration' => '14.05']],
        ]);

        self::assertTrue($probe('mp3', 'mp3', '0.000000')->lengthIsEstimated());
        self::assertFalse($probe('mp3', 'mp3', '0.025057')->lengthIsEstimated());
        self::assertFalse($probe('flac', 'flac', '0.000000')->lengthIsEstimated());
        self::assertFalse($probe('mov,mp4,m4a,3gp,3g2,mj2', 'mp3', '0.000000')->lengthIsEstimated());
    }

    /** A frame has 1,152 samples from 32 kHz on and 576 below. */
    public function testTheNumberOfPacketsGivesTheLengthOfAnMp3(): void
    {
        $length = static fn (string $rate): ?float => AudioProbeResult::fromProbeOutput([
            'format' => ['format_name' => 'mp3', 'start_time' => '0.0'],
            'streams' => [['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3', 'sample_rate' => $rate, 'duration' => '99.0']],
        ], 1000)->length();

        self::assertSame(24.0, $length('48000'));
        self::assertSame(24.0, $length('24000'));
    }

    public function testMissingAbsoluteIndexIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        AudioProbeResult::fromProbeOutput(['format' => ['format_name' => 'aac'], 'streams' => [
            ['codec_type' => 'audio', 'codec_name' => 'aac'],
        ]]);
    }
}
