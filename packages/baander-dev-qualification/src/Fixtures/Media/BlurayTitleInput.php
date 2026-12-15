<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * FFmpeg's explicit playlist selection on the synthetic HDMV release fixture: the folder and the
 * ISO decode the same playlist frame at the start and after both chapter boundaries, each frame
 * shows its chapter's colour marker, implicit selection keeps the long-playlist filter, and an
 * explicit missing playlist fails.
 */
final readonly class BlurayTitleInput
{
    public const string USAGE = 'Usage: php scripts/test.php run bluray-title-input FFMPEG HDMV_FOLDER HDMV_ISO' . "\n"
        . "Verifies FFmpeg's explicit playlist selection on the synthetic HDMV release fixture." . "\n";
    private const int FRAME_BYTES = 1920 * 1080 * 3;
    /** The first byte of the chapter marker pixel at x=160, y=110 in an RGB24 frame. */
    private const int MARKER = (110 * 1920 + 160) * 3;

    public function __construct(private CommandExecutor $executor, private string $ffmpeg) {}

    /**
     * @param list<string> $arguments FFMPEG HDMV_FOLDER HDMV_ISO
     * @param array<string,string> $environment
     * @param Closure():void $requirements checks the host PHP once the arguments parse
     */
    public static function main(array $arguments, array $environment, Closure $requirements): int
    {
        try {
            $options = CommandLine::parse($arguments, ['ffmpeg', 'hdmv_folder', 'hdmv_iso']);
        } catch (InvalidArgumentException $error) {
            fwrite(STDERR, $error->getMessage() . "\n" . self::USAGE);
            return 2;
        }
        $executor = null;
        try {
            $requirements();
            $executor = new EngineExecutor(new ExecutionContext($environment));
            new self($executor, self::existing((string) $options['ffmpeg']))->check(
                self::existing((string) $options['hdmv_folder']),
                self::existing((string) $options['hdmv_iso']),
            );
            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 1;
        } finally {
            $executor?->close();
        }
    }

    public function check(string $folder, string $iso): void
    {
        foreach (['0', '4.2', '8.2'] as $channel => $position) {
            $decoded = $this->frame($folder, $position);
            if ($decoded !== $this->frame($iso, $position)) {
                throw new RuntimeException(sprintf('Folder and ISO frames differ at %ss.', $position));
            }
            self::marker($decoded, $channel, $position);
            echo sprintf('Folder and ISO decoded the same playlist frame at %ss.', $position), "\n";
        }
        if ($this->decode($iso, '0', null)->exitCode === 0) {
            throw new RuntimeException('Implicit selection accepted a disc without a long playlist.');
        }
        if ($this->decode($iso, '0', 99999)->exitCode === 0) {
            throw new RuntimeException('Explicit selection accepted a missing playlist.');
        }
        echo "Implicit short-playlist and explicit missing-playlist checks passed.\n";
    }

    /** Fails unless the marker pixel is bright in the chapter's own channel and dark in the others. */
    public static function marker(string $frame, int $channel, string $position): void
    {
        $pixel = array_values(unpack('C3', $frame, self::MARKER) ?: []);
        $others = array_filter($pixel, static fn(int $value, int $index): bool => $index !== $channel && $value > 60, ARRAY_FILTER_USE_BOTH);
        if ($pixel[$channel] < 180 || $others !== []) {
            throw new RuntimeException(sprintf('Unexpected chapter marker at %ss: [%s]', $position, implode(', ', $pixel)));
        }
    }

    private function decode(string $source, string $position, ?int $playlist): ProcessResult
    {
        $select = $playlist === null ? [] : ['-playlist', (string) $playlist];
        return $this->executor->run(new ProcessSpec([
            $this->ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-threads', '2', '-ss', $position, '-protocol_whitelist', 'file,bluray',
            '-format_whitelist', 'mpegts', ...$select, '-i', 'bluray:' . $source,
            '-map', '0:v:0', '-an', '-frames:v', '1', '-filter_threads', '1',
            '-pix_fmt', 'rgb24', '-threads', '1', '-f', 'rawvideo', 'pipe:1',
        ], timeout: 60.0), new CompletionPolicy(null));
    }

    private function frame(string $source, string $position): string
    {
        $result = $this->decode($source, $position, 1);
        if ($result->exitCode !== 0) {
            throw new RuntimeException(sprintf('%s at %ss: %s', $source, $position, $result->stderr));
        }
        if (strlen($result->stdout) !== self::FRAME_BYTES) {
            throw new RuntimeException(sprintf('%s at %ss returned an unexpected frame size.', $source, $position));
        }
        return $result->stdout;
    }

    private static function existing(string $path): string
    {
        return realpath($path) ?: throw new RuntimeException('No such file or directory: ' . $path);
    }
}
