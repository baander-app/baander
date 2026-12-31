<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The commands the native execution daemon runs: FFmpeg or ffprobe, bare or under the disc runtime's
 * `confine` mode, and Poppler's PDF programs and Tesseract under that mode alone. The mode holds a command whose
 * input is a disc backup in a Landlock domain that reads only beneath the backup, because FFmpeg's DVD
 * demuxer and Blu-ray protocol open the backup's members by name and follow symbolic links. A PDF
 * program, whose memory faults a document can reach, also gets a syscall filter and resource limits.
 * A bare command that opens a disc input or a PDF is refused, so a launch site that skips the
 * confinement fails instead of reading either unconfined.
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

    /**
     * The environment of a command, which replaces the worker's and with it the worker's credentials.
     * Of the programs only Tesseract reads the OpenMP limit, which keeps it to one thread.
     */
    public const array ENVIRONMENT = ['PATH' => '/usr/bin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C', 'OMP_THREAD_LIMIT' => '1'];

    /** Tesseract is one of them: it reads the picture of a page, which the document decides. */
    private const array PDF_PROGRAMS = ['pdfinfo', 'pdftotext', 'pdftoppm', 'tesseract'];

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
        if (self::runsPdfProgram($argv)) {
            throw new NativeExecutionException('A PDF program runs only under the disc runtime confinement.', false);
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
     * Whether a command starts a PDF program, bare or under the launcher.
     *
     * @param non-empty-list<string> $argv
     */
    public static function runsPdfProgram(array $argv): bool
    {
        $program = $argv[0] === self::CONFINEMENT_LAUNCHER ? $argv[(int) array_search('--', $argv, true) + 1] ?? '' : $argv[0];

        return in_array(basename($program), self::PDF_PROGRAMS, true);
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
        if (self::runsPdfProgram($argv) && $counts !== ['--read' => 1, '--write' => 1]) {
            throw new NativeExecutionException('A PDF program is admitted with one document and one scratch folder.', false);
        }
        $argv[$index + 1] = self::program($program);

        return $argv;
    }

    private static function program(string $name): string
    {
        return match ($name) {
            'ffmpeg', '/usr/bin/ffmpeg' => '/usr/bin/ffmpeg',
            'ffprobe', '/usr/bin/ffprobe' => '/usr/bin/ffprobe',
            'pdfinfo', '/usr/bin/pdfinfo' => '/usr/bin/pdfinfo',
            'pdftotext', '/usr/bin/pdftotext' => '/usr/bin/pdftotext',
            'pdftoppm', '/usr/bin/pdftoppm' => '/usr/bin/pdftoppm',
            'tesseract', '/usr/bin/tesseract' => '/usr/bin/tesseract',
            default => throw new NativeExecutionException('Native executable is not allowed.', false),
        };
    }
}
