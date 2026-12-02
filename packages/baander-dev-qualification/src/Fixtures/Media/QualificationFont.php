<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/** The original subtitle qualification font: one staircase glyph at U+E000, CC0-1.0. */
final class QualificationFont
{
    public static function definition(): TrueTypeFont
    {
        return new TrueTypeFont(
            outlines: [
                '.notdef' => [],
                'space' => [],
                // An asymmetric staircase: a fallback missing-glyph box cannot match it.
                'marker' => [[[0, 0], [900, 0], [900, 200], [600, 200], [600, 500], [300, 500], [300, 800], [0, 800]]],
            ],
            characters: [0x20 => 'space', 0xE000 => 'marker'],
            advances: ['.notdef' => 1000, 'space' => 1000, 'marker' => 1000],
            names: [
                0 => 'Original Baander qualification artwork. CC0-1.0.',
                1 => 'Baander Qualification',
                2 => 'Regular',
                3 => 'BaanderQualification-1',
                4 => 'Baander Qualification',
                5 => 'Version 1.0',
                6 => 'BaanderQualification',
            ],
            unitsPerEm: 1000,
            ascent: 800,
            descent: -200,
            createdUnixTime: 0,
        );
    }
}
