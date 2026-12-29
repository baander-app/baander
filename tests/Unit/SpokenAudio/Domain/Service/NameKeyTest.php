<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\NameKey;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NameKeyTest extends TestCase
{
    #[TestWith(['N.O. Ellis', 'N. O. Ellis'])]
    #[TestWith(['N.O. Ellis', 'NO ELLIS'])]
    #[TestWith(['Søren Ærø', 'Soeren Aeroe'])]
    #[TestWith(["Rene\u{301} Ellis", 'René Ellis'])]
    #[TestWith(['René Ellis', 'Rene Ellis'])]
    #[TestWith(["Nora O'Brien", 'Nora O’Brien'])]
    public function testSpellingsOfOneName(string $one, string $other): void
    {
        self::assertSame(NameKey::of($one), NameKey::of($other));
    }

    #[TestWith(['Nora Ellis', 'Nora Ellison'])]
    #[TestWith(['กิน', 'กน'])]
    #[TestWith(['???', '!!!'])]
    public function testDifferentNames(string $one, string $other): void
    {
        self::assertNotSame(NameKey::of($one), NameKey::of($other));
    }

    public function testABookIsFoundByItsTitlesAndByThePeopleInEitherSpelling(): void
    {
        self::assertSame('salt road tides n o ellis ian reed noellis ianreed', NameKey::ofBook(['Salt Road', null, 'Tides'], ['N.O. Ellis', 'Ian Reed']));
    }
}
