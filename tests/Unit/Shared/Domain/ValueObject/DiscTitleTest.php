<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain\ValueObject;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DiscTitleTest extends TestCase
{
    public function testKeysRoundTripTheMetadataReadersIdentities(): void
    {
        self::assertEquals(new DiscTitle(DiscFormat::Dvd, 12), DiscTitle::fromKey('dvd:title:12'));
        self::assertSame('dvd:title:12', DiscTitle::fromKey('dvd:title:12')->key());
        self::assertEquals(new DiscTitle(DiscFormat::Bluray, 0), DiscTitle::fromKey('bluray:playlist:00000'));
        self::assertSame('bluray:playlist:00800', new DiscTitle(DiscFormat::Bluray, 800)->key());
    }

    #[TestWith(['dvd:title:0'])]
    #[TestWith(['dvd:title:01'])]
    #[TestWith(['dvd:title:100000'])]
    #[TestWith(['bluray:playlist:800'])]
    #[TestWith(['bluray:playlist:00800 '])]
    #[TestWith(['dvd:playlist:00800'])]
    public function testMalformedKeysAreRefused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        DiscTitle::fromKey($key);
    }

    public function testNumbersOutsideTheFormatsRangeAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DiscTitle(DiscFormat::Dvd, 0);
    }
}
