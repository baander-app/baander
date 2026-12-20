<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Domain\Model;

use App\Download\Domain\Model\DownloadPreset;
use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Model\RateMode;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadPresetTest extends TestCase
{
    public function testAPresetKeepsItsNameWithoutSurroundingSpaces(): void
    {
        $preset = $this->preset('  Tablet  ');

        self::assertSame('Tablet', $preset->getName());
    }

    public function testRenamingAPresetChangesOnlyItsName(): void
    {
        $preset = $this->preset('Tablet');
        $choices = $preset->getChoices();
        $created = $preset->getState()->updatedAt;

        $preset->rename(' Travel ');

        self::assertSame('Travel', $preset->getName());
        self::assertSame($choices, $preset->getChoices());
        self::assertFalse($preset->isDefault());
        self::assertGreaterThanOrEqual($created, $preset->getState()->updatedAt);
    }

    public function testMarkingAndUnmarkingTheDefault(): void
    {
        $preset = $this->preset('Tablet');

        $preset->markDefault();
        $marked = $preset->isDefault();
        $preset->unmarkDefault();

        self::assertTrue($marked);
        self::assertFalse($preset->isDefault());
    }

    /** @return iterable<string, array{string}> */
    public static function unusableNames(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ["  \t "];
        yield 'too long' => [str_repeat('n', DownloadPreset::NAME_LENGTH + 1)];
    }

    #[DataProvider('unusableNames')]
    public function testAPresetIsNotCreatedWithAnUnusableName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->preset($name);
    }

    #[DataProvider('unusableNames')]
    public function testAPresetIsNotRenamedToAnUnusableName(string $name): void
    {
        $preset = $this->preset('Tablet');

        try {
            $preset->rename($name);
            self::fail('The preset took an unusable name.');
        } catch (InvalidArgumentException) {
            self::assertSame('Tablet', $preset->getName());
        }
    }

    public function testStoredChoicesReadBackAsTheyWereMade(): void
    {
        $choices = new PresetChoices('4K', 'hevc', RateMode::Size, 4_000_000_000, ['dan', 'eng'], 'eng', true, true);

        self::assertEquals($choices, PresetChoices::fromArray($choices->toArray()));
    }

    private function preset(string $name): DownloadPreset
    {
        return DownloadPreset::create(
            new Uuid(),
            new PublicId(),
            $name,
            new PresetChoices('1080p', 'h264', RateMode::Quality, 3, ['eng'], null, false, false),
            false,
        );
    }
}
