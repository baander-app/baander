<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Disc;

use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Application\Port\DiscProbePortInterface;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use UnexpectedValueException;

/**
 * @phpstan-import-type DiscProbeMetadata from DiscProbePortInterface
 * @phpstan-import-type DiscChapter from DiscProbePortInterface
 * @phpstan-import-type DiscEntryPoint from DiscProbePortInterface
 * @phpstan-import-type BlurayEntryPoint from DiscProbePortInterface
 */
final class NativeDiscProbe implements DiscProbePortInterface
{
    private const string EXECUTABLE = '/usr/bin/baander-disc-probe';
    private const int TIMEOUT_SECONDS = 10;

    public function probe(string $libraryRoot, string $relativePath, ?string $format): ?array
    {
        $formats = $format === null ? ['dvd', 'bluray'] : [$format];
        foreach ($formats as $candidate) {
            try {
                $result = ProcessExecutor::exec(
                    [self::EXECUTABLE, $candidate, $libraryRoot, $relativePath],
                    self::TIMEOUT_SECONDS,
                    localEnvironment: NativeMediaCommand::ENVIRONMENT,
                );
            } catch (LocalProcessTimeoutException) {
                continue;
            }
            if ($result['code'] === 0) {
                return self::readMetadata($result['output'], $candidate);
            }
        }

        return null;
    }

    /**
     * @param 'dvd'|'bluray' $format
     * @return DiscProbeMetadata
     */
    private static function readMetadata(string $output, string $format): array
    {
        $metadata = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
        $titles = is_array($metadata) ? ($metadata['titles'] ?? null) : null;
        if (!is_array($metadata) || ($metadata['format'] ?? null) !== $format || !is_array($titles) || !array_is_list($titles)) {
            throw new UnexpectedValueException('Disc metadata has an invalid title table.');
        }

        $seen = [];
        $result = [];
        foreach ($titles as $title) {
            $number = is_array($title) ? ($title['number'] ?? null) : null;
            if (!is_int($number) || $number < ($format === 'dvd' ? 1 : 0) || $number > 99999) {
                throw new UnexpectedValueException('Disc metadata has an invalid title number.');
            }
            $key = $format === 'dvd' ? 'dvd:title:' . $number : sprintf('bluray:playlist:%05d', $number);
            if (($title['key'] ?? null) !== $key || isset($seen[$key])) {
                throw new UnexpectedValueException('Disc metadata has an invalid or duplicate title key.');
            }
            $seen[$key] = true;
            $duration = self::seconds($title['duration'] ?? null);
            $entry = [
                'key' => $key,
                'number' => $number,
                'duration' => $duration,
                'chapters' => self::readChapters($title['chapters'] ?? null, $duration),
            ];
            if ($format === 'dvd' && array_key_exists('entryPoints', $title)) {
                $entry['entryPoints'] = self::readEntryPoints($title['entryPoints'], $duration);
            }
            if ($format === 'bluray' && array_key_exists('entryPoints', $title)) {
                $entry['entryPoints'] = self::readBlurayEntryPoints($title['entryPoints'], $duration);
                // The reader states the keyframe gap exactly when it lists entry points.
                if (($entry['entryPoints'] === []) !== !array_key_exists('keyframeGap', $title)) {
                    throw new UnexpectedValueException('Disc metadata has entry points without a keyframe gap or the reverse.');
                }
                if ($entry['entryPoints'] !== []) {
                    $entry['keyframeGap'] = self::seconds($title['keyframeGap']);
                    if ($entry['keyframeGap'] <= 0.0) {
                        throw new UnexpectedValueException('Disc metadata has an invalid keyframe gap.');
                    }
                }
            }
            if ($format === 'dvd' && array_key_exists('linear', $title)) {
                $entry['linear'] = is_bool($title['linear'])
                    ? $title['linear']
                    : throw new UnexpectedValueException('Disc metadata has an invalid linear flag.');
            }
            $result[] = $entry;
        }

        return ['format' => $format, 'titles' => $result];
    }

    /** @return list<DiscChapter> */
    private static function readChapters(mixed $chapters, float $duration): array
    {
        if (!is_array($chapters) || !array_is_list($chapters)) {
            throw new UnexpectedValueException('Disc metadata has an invalid chapter table.');
        }
        $previousEnd = 0.0;
        $result = [];
        foreach ($chapters as $index => $chapter) {
            $number = $index + 1;
            if (!is_array($chapter) || ($chapter['number'] ?? null) !== $number) {
                throw new UnexpectedValueException('Disc metadata has an invalid chapter number.');
            }
            $start = self::seconds($chapter['start'] ?? null);
            $end = self::seconds($chapter['end'] ?? null);
            if ($start < $previousEnd || $start > $end || $end > $duration) {
                throw new UnexpectedValueException('Disc metadata has an invalid chapter timeline.');
            }
            $result[] = ['number' => $number, 'start' => $start, 'end' => $end];
            $previousEnd = $end;
        }

        return $result;
    }

    /**
     * The times a DVD time search reaches exactly, each with where the keyframe it lands on plays.
     *
     * @return list<DiscEntryPoint>
     */
    private static function readEntryPoints(mixed $entryPoints, float $duration): array
    {
        if (!is_array($entryPoints) || !array_is_list($entryPoints)) {
            throw new UnexpectedValueException('Disc metadata has an invalid entry point table.');
        }
        $result = [];
        foreach ($entryPoints as $entryPoint) {
            if (!is_array($entryPoint)) {
                throw new UnexpectedValueException('Disc metadata has an invalid entry point.');
            }
            $search = self::seconds($entryPoint['search'] ?? null);
            $start = self::seconds($entryPoint['start'] ?? null);
            $previous = array_last($result);
            if ($start > $duration || ($previous !== null && ($search <= $previous['search'] || $start <= $previous['start']))) {
                throw new UnexpectedValueException('Disc metadata has an invalid entry point timeline.');
            }
            $result[] = ['search' => $search, 'start' => $start];
        }

        return $result;
    }

    /**
     * The byte offsets into a Blu-ray playlist's stream at which a keyframe starts, each with the title
     * time the playlist's EP map gives that keyframe.
     *
     * @return list<BlurayEntryPoint>
     */
    private static function readBlurayEntryPoints(mixed $entryPoints, float $duration): array
    {
        if (!is_array($entryPoints) || !array_is_list($entryPoints)) {
            throw new UnexpectedValueException('Disc metadata has an invalid entry point table.');
        }
        $result = [];
        foreach ($entryPoints as $entryPoint) {
            $offset = is_array($entryPoint) ? ($entryPoint['offset'] ?? null) : null;
            if (!is_int($offset) || $offset < 0) {
                throw new UnexpectedValueException('Disc metadata has an invalid entry point.');
            }
            $start = self::seconds($entryPoint['start'] ?? null);
            $previous = array_last($result);
            if ($start > $duration || ($previous !== null && ($offset <= $previous['offset'] || $start <= $previous['start']))) {
                throw new UnexpectedValueException('Disc metadata has an invalid entry point timeline.');
            }
            $result[] = ['offset' => $offset, 'start' => $start];
        }

        return $result;
    }

    private static function seconds(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0) {
            throw new UnexpectedValueException('Disc metadata has an invalid time.');
        }

        return (float) $value;
    }
}
