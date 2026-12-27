<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The library files an FFmpeg or ffprobe command reads. FFmpeg opens an input by its name long after
 * the library resolved it, so a file swapped for a link in between would play another library's file,
 * and one swapped for a FIFO would hold the command. A step before the command opens each file,
 * checks that it still lies where it was resolved, and lets the command read the open descriptor.
 *
 * A library input is known by its format whitelist. Files the server wrote itself, disc backups,
 * which the disc runtime confines, and generated sources run as given.
 */
#[Exclude]
final class LibraryInputs
{
    private const string STEP = __DIR__ . '/../../../../bin/open-media-input.php';

    /**
     * @param non-empty-list<string> $command
     *
     * @return non-empty-list<string> the command, behind the step when it reads a library file
     */
    public static function hold(array $command): array
    {
        $paths = self::paths($command);

        return $paths === [] ? $command : [
            PHP_BINARY, '-n', '-d', 'display_startup_errors=0', '-d', 'display_errors=stderr', '-d', 'extension=pcntl',
            (string) realpath(self::STEP), ...$paths, '--', ...$command,
        ];
    }

    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    private static function paths(array $command): array
    {
        $libraryFormats = array_map(
            static fn (MediaKind $kind): string => implode(',', MediaContainer::demuxers($kind)),
            MediaKind::cases(),
        );
        $paths = [];
        $isLibraryInput = false;
        foreach ($command as $index => $argument) {
            $value = $command[$index + 1] ?? '';
            if ($argument === '-format_whitelist') {
                $isLibraryInput = in_array($value, $libraryFormats, true);
            } elseif ($argument === '-i') {
                if ($isLibraryInput) {
                    $paths[$value] = true;
                }
                $isLibraryInput = false;
            }
        }

        return array_map(strval(...), array_keys($paths));
    }
}
