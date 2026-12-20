<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Checks the codec and rate-control flags of every encoder against the options the image's FFmpeg
 * declares for that encoder. FFmpeg's command line accepts an option that any codec declares: an
 * option of another encoder is logged as unused and ignored, and an option no codec declares stops
 * every encode.
 */
final class EncoderOptionsMediaTest extends TestCase
{
    /** FFmpeg builds VideoToolbox only for Apple platforms, so the Linux image cannot vouch for these. */
    private const array UNBUILT_ENCODERS = ['hevc_videotoolbox', 'h264_videotoolbox'];

    /** @var array{cli: array<string, true>, generic: array<string, array{type: string, constants: list<string>}>}|null */
    private static ?array $declarations = null;

    #[DataProvider('encoders')]
    public function testFlagsUseOnlyOptionsTheEncoderDeclares(string $encoder): void
    {
        $flags = VideoProcessingRules::codecFlags($encoder) . ' ' . VideoProcessingRules::rateControlFlags($encoder, QualityTier::p1080());

        self::assertSame([], $this->undeclared($encoder, $flags), sprintf('%s: %s', $encoder, $flags));
    }

    public function testTheCheckRefusesWhatTheEncoderDoesNotDeclare(): void
    {
        self::assertSame(['-lookahead 0: no such option'], $this->undeclared('hevc_qsv', '-lookahead 0'));
        self::assertSame(['-look_ahead 0: no such option'], $this->undeclared('hevc_qsv', '-look_ahead 0'));
        self::assertSame(['-profile:v high: not one of the declared values'], $this->undeclared('hevc_qsv', '-profile:v high'));
        self::assertSame([], $this->undeclared('h264_qsv', '-look_ahead 0 -profile:v high'));
    }

    public function testTheUnbuiltEncodersAreAbsentFromTheImage(): void
    {
        foreach (self::UNBUILT_ENCODERS as $encoder) {
            self::assertStringContainsString('is not recognized', self::ffmpeg(['-h', 'encoder=' . $encoder]), $encoder);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        $encoders = ['libsvtav1', 'libvvenc'];
        foreach (HardwareAccelerator::cases() as $accelerator) {
            array_push($encoders, $accelerator->hevcEncoder(), $accelerator->h264Encoder());
        }
        foreach (array_diff($encoders, self::UNBUILT_ENCODERS) as $encoder) {
            yield $encoder => [$encoder];
        }
    }

    /**
     * Each option of the flags that neither the encoder, nor every encoder, nor the command line declares,
     * and each named value outside the option's declared values. An encoder's own declaration of a name
     * takes precedence, as libavcodec applies private options before the generic ones.
     *
     * @return list<string>
     */
    private function undeclared(string $encoder, string $flags): array
    {
        $declarations = self::declarations();
        $private = self::options(self::ffmpeg(['-h', 'encoder=' . $encoder]));
        $tokens = FFmpegArguments::flags($flags);
        self::assertSame(0, count($tokens) % 2, 'Every option takes a value: ' . $flags);
        $findings = [];
        for ($index = 0; $index < count($tokens); $index += 2) {
            [$option, $value] = [$tokens[$index], $tokens[$index + 1]];
            self::assertStringStartsWith('-', $option, $flags);
            $name = explode(':', substr($option, 1))[0];
            $declared = $private[$name] ?? $declarations['generic'][$name] ?? null;
            if ($declared === null) {
                if (!isset($declarations['cli'][$name])) {
                    $findings[] = sprintf('%s %s: no such option', $option, $value);
                }
                continue;
            }
            $named = preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1;
            $values = $declared['type'] === 'boolean' ? [...$declared['constants'], 'true', 'false'] : $declared['constants'];
            if ($named && $values !== [] && $declared['type'] !== 'flags' && !in_array($value, $values, true)) {
                $findings[] = sprintf('%s %s: not one of the declared values', $option, $value);
            }
        }

        return $findings;
    }

    /** @return array{cli: array<string, true>, generic: array<string, array{type: string, constants: list<string>}>} */
    private static function declarations(): array
    {
        if (self::$declarations !== null) {
            return self::$declarations;
        }
        $help = explode("\n", self::ffmpeg(['-h', 'full']));
        $heading = array_search('AVCodecContext AVOptions:', $help, true);
        self::assertIsInt($heading, 'ffmpeg -h full lists the AVCodecContext options');
        $commandLine = implode("\n", array_slice($help, 0, $heading));
        preg_match_all('/^-([A-Za-z0-9_-]+)/m', $commandLine, $cli);
        // The generic codec options run to the next unindented section heading.
        $section = [];
        foreach (array_slice($help, $heading + 1) as $line) {
            if ($line !== '' && !str_starts_with($line, ' ')) {
                break;
            }
            $section[] = $line;
        }
        $listing = implode("\n", $section);
        $generic = array_filter(
            self::options($listing),
            static fn(array $option): bool => $option['flags'][0] === 'E' && $option['flags'][3] === 'V',
        );

        return self::$declarations = [
            'cli' => array_fill_keys($cli[1], true),
            'generic' => array_map(static fn(array $option): array => ['type' => $option['type'], 'constants' => $option['constants']], $generic),
        ];
    }

    /**
     * The options an AVOptions listing declares, with their type, flags and named values.
     *
     * @return array<string, array{type: string, flags: string, constants: list<string>}>
     */
    private static function options(string $listing): array
    {
        $declared = [];
        $constants = [];
        $current = null;
        foreach (explode("\n", $listing) as $line) {
            if (preg_match('/^  -(\S+)\s+<(\w+)>\s+([A-Z.]{11})/', $line, $option) === 1) {
                $current = $option[1];
                $declared[$current] = ['type' => $option[2], 'flags' => $option[3]];
                $constants[$current] = [];
            } elseif ($current !== null && preg_match('/^ {5}(\S+)/', $line, $constant) === 1) {
                $constants[$current][] = $constant[1];
            } elseif (!str_starts_with($line, ' ')) {
                $current = null;
            }
        }
        $options = [];
        foreach ($declared as $name => $option) {
            $options[$name] = $option + ['constants' => $constants[$name] ?? []];
        }

        return $options;
    }

    /** @param list<string> $arguments */
    private static function ffmpeg(array $arguments): string
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', ...$arguments]);
        $process->setTimeout(30);
        $process->run();

        return $process->getOutput() . $process->getErrorOutput();
    }
}
