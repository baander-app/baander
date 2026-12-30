<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure;

use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Infrastructure\AudioFileReader;
use App\Transcode\Application\DTO\AudioProbeResult;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Application\Port\AudioProbePortInterface;
use App\Transcode\Application\Port\Sound\AudioDigestPort;
use Baander\MediaMetadata\FormatDetector;
use Baander\MediaMetadata\MetadataContentReader;
use Baander\MediaMetadata\Reader\AacReader;
use Baander\MediaMetadata\Reader\AiffReader;
use Baander\MediaMetadata\Reader\AsfReader;
use Baander\MediaMetadata\Reader\FlacReader;
use Baander\MediaMetadata\Reader\Id3Reader;
use Baander\MediaMetadata\Reader\Mp4Reader;
use Baander\MediaMetadata\Reader\OggReader;
use Baander\MediaMetadata\Reader\WavReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class AudioFileReaderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-audio-file-');
        file_put_contents($this->path, 'audio');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    /** The database takes no chapter that ends before it begins, and one refusal undoes the import of the whole message. */
    public function testAChapterAtAnImpossibleTimeIsLeftOut(): void
    {
        $sheet = "FILE \"book.mp3\" MP3\nTRACK 01 AUDIO\nINDEX 01 00:00:00\nTRACK 02 AUDIO\nINDEX 01 01:00:00\nTRACK 03 AUDIO\nINDEX 01 153722867280913:00:00\n";

        $read = $this->reader($this->probed(120.0))->read($this->path, $sheet);

        self::assertEquals([new Chapter(null, 0, 60_000), new Chapter(null, 60_000, Chapter::OPEN_END)], $read->chapters);
    }

    /** A container can state any length, and in milliseconds this one is past the largest integer. */
    public function testAFileOfAnImpossibleLengthIsDamaged(): void
    {
        $contents = $this->reader($this->probed(20_000_000_000_000_000.0))->read($this->path)->contents;

        self::assertSame([AudioCondition::Damaged, 0], [$contents->condition, $contents->length]);
    }

    /** The import counts the file as failed then, and the next scan reads it again. */
    public function testAProbeThatRanOutOfTimeSaysNothingOfTheFile(): void
    {
        $probe = $this->createStub(AudioProbePortInterface::class);
        $probe->method('probeAudio')->willThrowException(new MediaProbeTimeoutException('FFprobe was not done after 900 seconds.'));

        $this->expectException(MediaProbeTimeoutException::class);
        $this->reader($probe)->read($this->path);
    }

    public function testAFileThatFfprobeCannotReadIsDamaged(): void
    {
        $probe = $this->createStub(AudioProbePortInterface::class);
        $probe->method('probeAudio')->willThrowException(new RuntimeException('Invalid data found when processing input'));

        self::assertSame(AudioCondition::Damaged, $this->reader($probe)->read($this->path)->contents->condition);
    }

    private function probed(float $seconds): AudioProbePortInterface
    {
        $probe = $this->createStub(AudioProbePortInterface::class);
        $probe->method('probeAudio')->willReturn(new AudioProbeResult('mp3', 0, 'mp3', 1, 44100, 64000, $seconds));

        return $probe;
    }

    private function reader(AudioProbePortInterface $probe): AudioFileReader
    {
        $logger = new NullLogger();
        $digests = $this->createStub(AudioDigestPort::class);
        $digests->method('digest')->willReturn(str_repeat('a', 32));

        return new AudioFileReader($probe, $digests, new MetadataContentReader(
            new FormatDetector(),
            new Id3Reader($logger),
            new FlacReader($logger),
            new OggReader($logger),
            new WavReader($logger),
            new Mp4Reader($logger),
            new AsfReader($logger),
            new AiffReader($logger),
            new AacReader($logger),
        ));
    }
}
