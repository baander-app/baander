<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\DevQualification\Fixtures\Media\MersenneTwister;
use Baander\DevQualification\Fixtures\Media\Pcg64;
use Baander\DevQualification\Fixtures\Media\QualificationFont;
use Baander\DevQualification\Fixtures\Media\SyntheticMelody;
use Baander\DevQualification\Fixtures\Media\WaveFile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Reference values come from CPython 3.13's random module and NumPy 2.5's default_rng. */
final class SyntheticMediaTest extends TestCase
{
    public function testMersenneTwisterReproducesTheSeededIntroStream(): void
    {
        $words = new MersenneTwister(104729);
        self::assertSame([926478292, 2632865282, 2145787404], [$words->nextUint32(), $words->nextUint32(), $words->nextUint32()]);
        $wide = new MersenneTwister(2 ** 40 + 5);
        self::assertSame([2166296868, 2220160828], [$wide->nextUint32(), $wide->nextUint32()]);
        self::assertSame([3, 9, 7, 4, 4, 7, 3, 3, 2, 3, 0, 0], self::draw(new MersenneTwister(104729), 12));
        self::assertSame([7, 2, 5, 7, 6, 0, 0, 5, 6, 8, 8, 9], self::draw(new MersenneTwister(7919), 12));
    }

    public function testPcg64ReproducesTheSeededOutroStream(): void
    {
        $generator = new Pcg64(104729);
        self::assertSame([0x3E3AC994, 0x3119349D], $generator->next64());
        self::assertSame([0x430837D2, 0x2D89AF2A], $generator->next64());
        self::assertSame([2, 1, 2, 1, 2, 9, 0, 7, 3, 8, 4, 8], self::draw(new Pcg64(104729), 12));
        self::assertSame([4, 6, 6, 3, 4, 5, 0, 0, 6, 6, 7, 5], self::draw(new Pcg64(7919), 12));
        $shifts = array_map(static fn(int $number): int => new Pcg64(15485863 + $number)->integer(-8, 9), range(1, 14));
        self::assertSame([0, -8, 0, -8, 7, -8, -6, 4, -3, 0, -2, 6, -2, 6], $shifts);
        self::assertSame([164.81, 146.83, 164.81], new Pcg64(104729)->choices(SyntheticMelody::NOTES, 3));
    }

    public function testPcg64RejectsRangesItsProductCannotHold(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Pcg64(1)->integer(0, 2 ** 31 + 1);
    }

    public function testQualificationFontCompilesToTheCommittedFile(): void
    {
        // The committed tests/Fixtures/Transcode/Subtitles/qualification.ttf, pinned by hash so the test needs no fixture files.
        $font = QualificationFont::definition()->compile();
        self::assertSame(1116, strlen($font));
        self::assertSame('3092eda399e64a862fd78fb67f750447fee703506b7469d12d3a6878b2621002', hash('sha256', $font));
    }

    public function testMelodyHelpersReverseAndOverwriteWholeSamples(): void
    {
        $pcm = pack('v*', 1, 2, 0xFFFF, 0x8000);
        self::assertSame(pack('v*', 0x8000, 0xFFFF, 2, 1), SyntheticMelody::reversed($pcm));
        $track = str_repeat("\0\0", SyntheticMelody::RATE * 3);
        $segment = str_repeat("\x01\x02", SyntheticMelody::RATE);
        $written = SyntheticMelody::overwrite($track, $segment, 1);
        self::assertSame(str_repeat("\0\0", SyntheticMelody::RATE) . $segment . str_repeat("\0\0", SyntheticMelody::RATE), $written);
        $this->expectException(InvalidArgumentException::class);
        SyntheticMelody::overwrite($track, $segment . $segment, 2);
    }

    public function testWaveHeaderDescribesMonoSixteenBitPcm(): void
    {
        $path = sys_get_temp_dir() . '/baander-wave-' . bin2hex(random_bytes(6)) . '.wav';
        try {
            WaveFile::writeMono16($path, 11025, "\x01\x00\x02\x00");
            self::assertSame(
                'RIFF' . pack('V', 40) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 11025, 22050, 2, 16) . 'data' . pack('V', 4) . "\x01\x00\x02\x00",
                file_get_contents($path),
            );
        } finally {
            @unlink($path);
        }
    }

    public function testIndentedJsonKeepsTheManifestLayout(): void
    {
        $document = IndentedJson::encode(['path' => 'a/b.mkv', 'origin' => 0.0, 'count' => 0, 'empty' => [], 'probe' => new \stdClass(), 'name' => "\u{E9}"]);
        self::assertSame(
            "{\n  \"path\": \"a/b.mkv\",\n  \"origin\": 0.0,\n  \"count\": 0,\n  \"empty\": [],\n  \"probe\": {},\n  \"name\": \"\\u00e9\"\n}",
            $document,
        );
    }

    public function testCommandLineAcceptsOptionsAroundPositionals(): void
    {
        self::assertSame(
            ['ffmpeg' => 'ffmpeg', 'variant' => '2', 'output' => '/tmp/out'],
            CommandLine::parse(['/tmp/out', '--variant', '2'], ['output'], ['ffmpeg' => 'ffmpeg', 'variant' => '1']),
        );
        self::assertSame(
            ['delayed-titles' => true, 'output' => 'out'],
            CommandLine::parse(['--delayed-titles', 'out'], ['output'], ['delayed-titles' => false]),
        );
        self::assertSame(['directory' => null], CommandLine::parse([], ['directory?']));
        self::assertSame(['ffmpeg' => '/opt/ffmpeg', 'output' => '--odd'], CommandLine::parse(['--ffmpeg=/opt/ffmpeg', '--', '--odd'], ['output'], ['ffmpeg' => 'ffmpeg']));
    }

    public function testCommandLineRejectsUnknownOptionsAndMissingArguments(): void
    {
        foreach ([[['out', '--unknown'], ['output']], [[], ['output']], [['a', 'b'], ['output']], [['--variant'], []]] as [$arguments, $positionals]) {
            try {
                CommandLine::parse($arguments, $positionals, ['variant' => '1']);
                self::fail('Accepted ' . implode(' ', $arguments));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return list<int> */
    private static function draw(MersenneTwister|Pcg64 $generator, int $count): array
    {
        $values = [];
        for ($index = 0; $index < $count; $index++) {
            $values[] = $generator instanceof Pcg64 ? $generator->integer(0, 10) : $generator->below(10);
        }
        return $values;
    }
}
