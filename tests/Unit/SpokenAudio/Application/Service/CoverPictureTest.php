<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Service;

use App\SpokenAudio\Application\Service\CoverPicture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CoverPictureTest extends TestCase
{
    #[TestWith([1, 1, true])]
    #[TestWith([10_000, 10_000, true])]
    #[TestWith([30_000, 3000, true])]
    #[TestWith([30_001, 1, false])]
    #[TestWith([1, 30_001, false])]
    #[TestWith([10_001, 10_000, false])]
    #[TestWith([4_294_967_295, 1, false])]
    #[TestWith([0, 100, false])]
    public function testAPictureOfAnImpossibleSizeIsNone(int $width, int $height, bool $isPicture): void
    {
        $header = "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('N2', $width, $height) . "\x08\x02\0\0\0" . pack('N', 0);

        self::assertSame($isPicture, CoverPicture::of($header) !== null);
    }

    public function testATextIsNoPicture(): void
    {
        self::assertNull(CoverPicture::of('<html>'));
        self::assertNull(CoverPicture::of(null));
    }
}
