<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Tests\Fixtures\Transcode\StreamsTurnedSources;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SegmentEncoderTurnedSourceMediaTest extends TestCase
{
    use StreamsTurnedSources;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-turned-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('turns')]
    public function testATurnedSourceStreamsUpright(int $degrees, ?QualityTier $tier): void
    {
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'));

        $this->assertStandsUpright($encoder, $degrees, $tier);
    }
}
