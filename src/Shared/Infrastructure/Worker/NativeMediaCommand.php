<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The commands the native execution daemon runs: FFmpeg or ffprobe, bare or under the disc runtime's
 * `confine` mode. That mode holds a command whose input is a disc backup in a Landlock domain that
 * reads only beneath the backup, because FFmpeg's DVD demuxer and Blu-ray protocol open the backup's
 * members by name and follow symbolic links. A bare command that opens a disc input is refused, so a
 * launch site that skips the confinement fails instead of reading disc members unconfined.
 */
#[Exclude]
final class NativeMediaCommand
{
    public const string CONFINEMENT_LAUNCHER = '/usr/bin/baander-disc-menu';

    /**
     * The niceness of a background command, such as a download's encode: the lowest CPU priority,
     * beneath the daemon's own niceness for live commands. No client can raise a command's priority.
     */
    public const int BACKGROUND_NICENESS = 19;

    /** The launcher's limit on read paths and on write directories. */
    private const int CONFINED_PATHS = 8;

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string> the command with absolute executable paths
     */
    public static function admit(array $argv): array
    {
        if ($argv[0] === self::CONFINEMENT_LAUNCHER) {
            return self::admitConfined($argv);
        }
        $argv[0] = self::program($argv[0]);
        if (self::opensDiscInput($argv)) {
            throw new NativeExecutionException('A disc input runs only under the disc runtime confinement.', false);
        }

        return $argv;
    }

    /**
     * The niceness a submission asks for: the daemon's own niceness when it names none, or the
     * background niceness.
     */
    public static function niceness(mixed $requested): int
    {
        return match ($requested) {
            null => NativeExecutionDaemon::COMMAND_NICENESS,
            self::BACKGROUND_NICENESS => self::BACKGROUND_NICENESS,
            default => throw new NativeExecutionException('Unsupported native command priority.', false),
        };
    }

    /**
     * Whether a command opens a DVD title, which only `-f dvdvideo` selects, or a Blu-ray playlist
     * through a `bluray:` URL, alone or nested in another protocol's URL. An absolute path is a file,
     * whatever its name contains.
     *
     * @param list<string> $argv
     */
    public static function opensDiscInput(array $argv): bool
    {
        foreach ($argv as $index => $argument) {
            if (($argument === '-f' && ($argv[$index + 1] ?? null) === 'dvdvideo')
                || (!str_starts_with($argument, '/') && preg_match('/(?:^|[:,])bluray:/', $argument) === 1)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function admitConfined(array $argv): array
    {
        $counts = ['--read' => 0, '--write' => 0];
        $index = 2;
        while (isset($counts[$argv[$index] ?? '']) && str_starts_with($argv[$index + 1] ?? '', '/')) {
            ++$counts[$argv[$index]];
            $index += 2;
        }
        $program = $argv[$index + 1] ?? null;
        if (($argv[1] ?? null) !== 'confine' || ($argv[$index] ?? null) !== '--' || $program === null
            || $counts['--read'] === 0 || max($counts) > self::CONFINED_PATHS
        ) {
            throw new NativeExecutionException('The disc runtime is admitted only to confine one media command.', false);
        }
        $argv[$index + 1] = self::program($program);

        return $argv;
    }

    private static function program(string $name): string
    {
        return match ($name) {
            'ffmpeg', '/usr/bin/ffmpeg' => '/usr/bin/ffmpeg',
            'ffprobe', '/usr/bin/ffprobe' => '/usr/bin/ffprobe',
            default => throw new NativeExecutionException('Native executable is not allowed.', false),
        };
    }
}
