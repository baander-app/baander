<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\TrackLanguage;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TrackLanguageTest extends TestCase
{
    #[TestWith(['da', 'dan'])]
    #[TestWith(['dan', 'dan'])]
    #[TestWith(['de', 'deu'])]
    #[TestWith(['ger', 'ger'])]
    #[TestWith(['pt-BR', 'por'])]
    #[TestWith(['zh_Hant', 'zho'])]
    #[TestWith([' EN ', 'eng'])]
    #[TestWith(['und', 'und'])]
    #[TestWith(['', 'und'])]
    #[TestWith(['xx', 'und'])]
    #[TestWith(['Danish', 'und'])]
    public function testATagBecomesTheThreeLetterCodeMp4Holds(string $tag, string $code): void
    {
        self::assertSame($code, TrackLanguage::code($tag));
    }

    #[TestWith(['rum', 'rum', ''])]
    #[TestWith(['und', 'und', ''])]
    #[TestWith(['Romanian', 'rum', 'Romanian'])]
    #[TestWith(['', 'rum', ''])]
    public function testATitleThatRepeatsTheLanguageTagIsNoTitle(string $title, string $tag, string $written): void
    {
        self::assertSame($written, TrackLanguage::title($title, $tag));
    }
}
