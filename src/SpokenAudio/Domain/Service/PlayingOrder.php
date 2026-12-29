<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Puts the files of one book in the order in which they play.
 *
 * Three numberings compete: the disc and track tags, the numbers of the folders with the track tag,
 * and the numbers of the folders with those of the file name. The one that gives the most files a
 * number of their own wins, and the earlier one wins a tie, because discs often start again at track
 * 1 without a disc tag, and some programs write track 1 into every file.
 */
final readonly class PlayingOrder
{
    /**
     * @param non-empty-list<SpokenAudioFile> $files
     *
     * @return non-empty-list<SpokenAudioFile>
     */
    public function of(array $files): array
    {
        // A file without a number comes last: the tilde sorts after every digit.
        $keys = array_map(
            static fn (SpokenAudioFile $file, ?string $number): string => ($number ?? '~') . "\0" . NameReading::sortKey($file->path),
            $files,
            self::numbering($files),
        );
        array_multisort($keys, SORT_STRING, $files);

        return $files;
    }

    /**
     * @param non-empty-list<SpokenAudioFile> $files
     *
     * @return non-empty-list<?string> the number of each file, null where the numbering has none
     */
    private static function numbering(array $files): array
    {
        $everyFileHasADisc = array_all($files, static fn (SpokenAudioFile $file): bool => $file->disc !== null);
        $numberings = [
            array_map(static fn (SpokenAudioFile $file): ?string => self::tagNumber($file, $everyFileHasADisc ? (string) $file->disc : ''), $files),
            array_map(static fn (SpokenAudioFile $file): ?string => self::tagNumber($file, $file->folder()), $files),
            array_map(self::nameNumber(...), $files),
        ];

        $best = $numberings[0];
        foreach ($numberings as $numbering) {
            if (self::distinctNumbers($numbering) > self::distinctNumbers($best)) {
                $best = $numbering;
            }
        }

        return $best;
    }

    private static function tagNumber(SpokenAudioFile $file, string $disc): ?string
    {
        return $file->track !== null ? NameReading::numbersKey("{$disc}/{$file->track}") : null;
    }

    private static function nameNumber(SpokenAudioFile $file): ?string
    {
        return preg_match('/\d/', $file->stem()) === 1 ? NameReading::numbersKey("{$file->folder()}/{$file->stem()}") : null;
    }

    /** @param list<?string> $numbering */
    private static function distinctNumbers(array $numbering): int
    {
        return array_filter($numbering, is_string(...)) |> array_unique(...) |> count(...);
    }
}
