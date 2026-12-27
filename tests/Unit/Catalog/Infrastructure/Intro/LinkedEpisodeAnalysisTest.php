<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Intro;

use App\Catalog\Infrastructure\Intro\TranscodeIntroAudioExtractor;
use App\Catalog\Infrastructure\Outro\TranscodeOutroVisualEvidence;
use App\Transcode\Application\Port\Intro\RawAudioFingerprint;
use App\Transcode\Application\Port\Intro\RawAudioFingerprintPort;
use App\Transcode\Application\Port\Outro\RawCreditFramesPort;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** A media command opens a library file at its real path only, and an episode can be a link inside its library. */
final class LinkedEpisodeAnalysisTest extends TestCase
{
    public function testTheAnalysisOfALinkedEpisodeReadsTheFileItLeadsTo(): void
    {
        $library = realpath(sys_get_temp_dir()) . '/baander-linked-episode-' . bin2hex(random_bytes(8));
        mkdir($library);
        file_put_contents($library . '/S01E01.mkv', 'the episode');
        symlink('S01E01.mkv', $library . '/Pilot.mkv');
        $opened = [];
        $fingerprints = $this->createStub(RawAudioFingerprintPort::class);
        $fingerprints->method('extract')->willReturnCallback(static function (string $path) use (&$opened): RawAudioFingerprint {
            $opened[] = basename($path);

            return new RawAudioFingerprint([], 1.0, 1.0, 'v1');
        });
        $frames = $this->createStub(RawCreditFramesPort::class);
        $frames->method('extract')->willReturnCallback(static function (string $path) use (&$opened): array {
            $opened[] = basename($path);

            return [];
        });
        try {
            new TranscodeIntroAudioExtractor($fingerprints)->extract($library . '/Pilot.mkv', 1, 0, 1000);
            new TranscodeOutroVisualEvidence($frames)->frames($library . '/Pilot.mkv', 0, 1000);
            new TranscodeOutroVisualEvidence($frames)->frames($library . '/missing.mkv', 0, 1000);
        } finally {
            new Filesystem()->remove($library);
        }

        self::assertSame(['S01E01.mkv', 'S01E01.mkv', 'missing.mkv'], $opened);
    }
}
