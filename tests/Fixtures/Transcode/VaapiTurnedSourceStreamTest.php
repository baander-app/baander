<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Streams videos that carry a display matrix through the VAAPI streaming command on the host's render
 * node. It runs by hand, as {@see VaapiToneMapStreamTest} does and for the same reason.
 */
final class VaapiTurnedSourceStreamTest extends TestCase
{
    use StreamsOnTheRenderNode;
    use StreamsTurnedSources;

    #[DataProvider('turns')]
    public function testATurnedSourceStreamsUpright(int $degrees, ?QualityTier $tier): void
    {
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::fromEncoderName(self::ENCODER, self::RENDER_NODE));

        $this->assertStandsUpright($encoder, $degrees, $tier);
    }
}
