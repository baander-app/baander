<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The commands the native execution daemon runs: FFmpeg or ffprobe, bare or under the disc runtime's
 * `confine` mode, and the programs that read a document under that mode alone: Poppler's PDF programs, the
 * comic reader, Tesseract and the reader of books. The mode holds a command whose input is a disc backup in
 * a Landlock domain that reads only beneath the backup, because FFmpeg's DVD demuxer and Blu-ray protocol
 * open the backup's members by name and follow symbolic links. A program for a document, whose memory
 * faults the document can reach, also gets a syscall filter and resource limits, and so do FFmpeg and
 * ffprobe on the picture of a page, which DOCUMENT_MODE asks for. A bare command that opens a disc input or
 * a document is refused, so a launch site that skips the confinement fails instead of reading either
 * unconfined.
 */
#[Exclude]
final class NativeMediaCommand
{
    public const string CONFINEMENT_LAUNCHER = '/usr/bin/baander-disc-menu';

    /** Holds FFmpeg or ffprobe under the launcher to the rules of the programs for documents. */
    public const string DOCUMENT_MODE = '--document';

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
    private const array DOCUMENT_PROGRAMS = ['pdfinfo', 'pdftotext', 'pdftoppm', 'tesseract', 'baander-comic'];

    /** Under the launcher PHP runs the reader of books and nothing else. The daemon runs no other PHP. */
    private const string PHP = '/usr/local/bin/php';

    /** The script that reads what was unpacked of a book, and the folder with its classes. PHP can read these and the scratch folder alone. */
    private const string BOOK_READER = __DIR__ . '/../../../../bin/book-reader.php';
    private const string BOOK_READER_CLASSES = __DIR__ . '/../../../Transcode/Infrastructure/Book';

    /** PHP without the settings and extensions of the image, and with its messages where the caller finds them. The launcher limits the memory that PHP does not count. */
    private const array PHP_OPTIONS = ['-n', '-d', 'memory_limit=256M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'allow_url_fopen=0'];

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
        if (self::readsDocument($argv)) {
            throw new NativeExecutionException('A program for documents runs only under the disc runtime confinement.', false);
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
     * Whether a command reads a document: by its program, bare or under the launcher, or by the launcher's mode.
     * PHP does so under the launcher alone; a bare one is some other script, which admit() refuses as every
     * program that it does not know.
     *
     * @param non-empty-list<string> $argv
     */
    public static function readsDocument(array $argv): bool
    {
        $isConfined = $argv[0] === self::CONFINEMENT_LAUNCHER;
        $program = $isConfined ? self::confinedProgram($argv) : $argv[0];

        return ($isConfined && (($argv[2] ?? null) === self::DOCUMENT_MODE || basename($program) === 'php')) || in_array(basename($program), self::DOCUMENT_PROGRAMS, true);
    }

    /**
     * The reader of books under the launcher.
     *
     * @return non-empty-list<string>
     */
    public static function bookReader(string $task, string $scratch): array
    {
        [$script, $classes] = array_map(realpath(...), [self::BOOK_READER, self::BOOK_READER_CLASSES]);

        return [
            self::CONFINEMENT_LAUNCHER, 'confine', '--read', (string) $script, '--read', (string) $classes, '--write', $scratch,
            '--', 'php', ...self::PHP_OPTIONS, (string) $script, $task, $scratch,
        ];
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function admitConfined(array $argv): array
    {
        if (basename(self::confinedProgram($argv)) === 'php') {
            return self::admitBookReader($argv);
        }
        $counts = ['--read' => 0, '--write' => 0];
        $index = ($argv[2] ?? null) === self::DOCUMENT_MODE ? 3 : 2;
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
        if (self::readsDocument($argv) && $counts !== ['--read' => 1, '--write' => 1]) {
            throw new NativeExecutionException('A program for documents is admitted with one document and one scratch folder.', false);
        }
        $argv[$index + 1] = self::program($program);

        return $argv;
    }

    /** @param non-empty-list<string> $argv */
    private static function confinedProgram(array $argv): string
    {
        return $argv[(int) array_search('--', $argv, true) + 1] ?? '';
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function admitBookReader(array $argv): array
    {
        [$task, $scratch] = array_slice($argv, -2);
        $command = self::bookReader($task, $scratch);
        if ($argv !== $command || !str_starts_with($scratch, '/')) {
            throw new NativeExecutionException('PHP is admitted only to read a book.', false);
        }
        $command[(int) array_search('php', $command, true)] = self::PHP;

        return $command;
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
            'baander-comic', '/usr/bin/baander-comic' => '/usr/bin/baander-comic',

            default => throw new NativeExecutionException('Native executable is not allowed.', false),
        };
    }
}
