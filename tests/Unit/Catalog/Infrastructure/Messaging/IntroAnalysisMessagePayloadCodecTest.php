<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Messaging;

use App\Catalog\Application\Command\RunIntroAnalysisInlineCommand;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;
use App\Catalog\Infrastructure\Messaging\CatalogMessagePayloadCodec;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class IntroAnalysisMessagePayloadCodecTest extends TestCase
{
    public function testDrainWakeupRoundTrip(): void
    {
        $codec = new CatalogMessagePayloadCodec();
        self::assertEquals(new DrainIntroAnalysisMessage(), $codec->decode('catalog.drain_intro_analysis', []));
    }

    public function testInlineRetryRetainsTheRequestedSeason(): void
    {
        $codec = new CatalogMessagePayloadCodec();
        $message = new RunIntroAnalysisInlineCommand(Uuid::v7(), Uuid::v7());
        $payload = array_combine($codec->fields('catalog.run_intro_inline'), $codec->encode($message));
        self::assertEquals($message, $codec->decode('catalog.run_intro_inline', $payload));
    }
}
