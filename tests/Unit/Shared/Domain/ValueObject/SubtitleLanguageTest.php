<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain\ValueObject;

use App\Shared\Domain\ValueObject\SubtitleLanguage;
use PHPUnit\Framework\TestCase;

final class SubtitleLanguageTest extends TestCase
{
    public function testNormalizesAliasesAndRejectsMalformedProbeLanguageLabels(): void
    {
        self::assertSame('en', SubtitleLanguage::normalize('eng'));
        self::assertSame('de', SubtitleLanguage::normalize('ger'));
        self::assertSame('fr-ca', SubtitleLanguage::normalize('FRE_CA'));
        self::assertSame('pt-br', SubtitleLanguage::normalize(' pt-BR '));
        self::assertSame('und', SubtitleLanguage::normalize('English'));
        self::assertSame('und', SubtitleLanguage::normalize('en--gb'));
        self::assertSame('und', SubtitleLanguage::normalize('en subtitle'));
        self::assertSame('und', SubtitleLanguage::normalize(''));
    }
}
