<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\NameKey;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NameKeyTest extends TestCase
{
    #[TestWith(['B.O. Kjer', 'B. O. Kjer'])]
    #[TestWith(['B.O. Kjer', 'BO KJER'])]
    #[TestWith(['Søren Ærø', 'Soeren Aeroe'])]
    #[TestWith(["Rene\u{301} Kjer", 'René Kjer'])]
    #[TestWith(['René Kjer', 'Rene Kjer'])]
    #[TestWith(["Nora O'Brien", 'Nora O’Brien'])]
    public function testSpellingsOfOneName(string $one, string $other): void
    {
        self::assertSame(NameKey::of($one), NameKey::of($other));
    }

    #[TestWith(['Bodil Kjer', 'Bodil Kjersgaard'])]
    #[TestWith(['กิน', 'กน'])]
    #[TestWith(['???', '!!!'])]
    public function testDifferentNames(string $one, string $other): void
    {
        self::assertNotSame(NameKey::of($one), NameKey::of($other));
    }

    public function testABookIsFoundByItsTitlesAndByThePeopleInEitherSpelling(): void
    {
        self::assertSame('salt road tides b o kjer dirch passer bokjer dirchpasser', NameKey::ofBook(['Salt Road', null, 'Tides'], ['B.O. Kjer', 'Dirch Passer']));
    }
}
