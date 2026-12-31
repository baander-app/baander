<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\BookText;
use App\Books\Domain\ValueObject\SectionText;
use PHPUnit\Framework\TestCase;

final class BookTextTest extends TestCase
{
    private const string TALE = 'Fyret blinkede to gange, og så var der stille på øen. ';

    public function testOneTextHasOneDigestHoweverItIsDivided(): void
    {
        $tale = str_repeat(self::TALE, 40);
        $divided = [new SectionText("\u{FFFC}"), new SectionText(trim(mb_substr($tale, 0, 540))), new SectionText(str_replace('blinkede', "blin\u{AD}kede", mb_substr($tale, 540)))];

        self::assertNotNull(BookText::digest([new SectionText($tale)]));
        self::assertSame(BookText::digest([new SectionText($tale)]), BookText::digest($divided));
        self::assertNotSame(BookText::numbering([new SectionText($tale)]), BookText::numbering($divided));
    }

    public function testAnotherTextOrAnotherOrderHasAnotherDigest(): void
    {
        [$one, $two] = [new SectionText(str_repeat(self::TALE, 30)), new SectionText(str_repeat('Skibet sejlede ud. ', 60))];

        self::assertNotSame(BookText::digest([$one, $two]), BookText::digest([$two, $one]));
        self::assertNotSame(BookText::digest([$one]), BookText::digest([$one, $two]));
    }

    public function testAFewWordsTellNoBook(): void
    {
        self::assertNull(BookText::digest([new SectionText("\u{FFFC}"), new SectionText('Bind 2')]));
    }

    public function testPlacesHaveTheSameNumbersOnlyInTheSameSections(): void
    {
        self::assertNotSame(
            BookText::numbering([new SectionText('ab'), new SectionText('c')]),
            BookText::numbering([new SectionText('a'), new SectionText('bc')]),
        );
    }
}
