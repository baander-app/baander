<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use RuntimeException;

/**
 * A regular file that was opened first and judged afterwards. People outside the server can write
 * into a library and swap a file for a link between a check of its name and a later open, so every
 * use goes through this descriptor and never through the name again.
 *
 * The descriptor closes with the last reference to the object or its stream, and its number may then
 * belong to another file.
 *
 * bin/open-media-input.php loads this class without the autoloader, so it uses no other class of
 * the application.
 */
final class OpenedFile
{
    private const int TYPE_MASK = 0o170000;
    private const int REGULAR = 0o100000;

    /** What the kernel appends to the place of a descriptor whose name was removed or replaced. */
    private const string UNLINKED = ' (deleted)';

    /**
     * @param resource $stream
     * @param string   $place  the file's real path when it was opened
     */
    private function __construct(
        public readonly mixed $stream,
        private readonly int $descriptor,
        public readonly string $place,
        public readonly int $size,
        public readonly int $modifiedAt,
        private readonly string $extension,
    ) {
    }

    /**
     * Opens a path that a library check resolved before. Null unless it still leads to a readable
     * regular file at exactly this place, with no link on the way.
     */
    public static function at(string $resolvedPath): ?self
    {
        $file = self::open($resolvedPath);
        if ($file === null || $file->place === $resolvedPath) {
            return $file;
        }
        clearstatcache(true);

        return self::isOtherSpelling($file->place, $resolvedPath)
            && realpath($resolvedPath) === $resolvedPath
            && self::isSameNode(fstat($file->stream), @stat($resolvedPath)) ? $file : null;
    }

    /** Null unless the path leads to a readable regular file whose real place lies inside the root. */
    public static function inside(string $root, string $path): ?self
    {
        clearstatcache(true);
        $root = realpath($root);
        $file = $root === false ? null : self::open($path);
        if ($file === null) {
            return null;
        }
        $root = rtrim($root, '/');
        $depth = substr_count($root, '/') + 1;
        $folder = explode('/', $file->place)
            |> (static fn (array $names): array => array_slice($names, 0, $depth))
            |> (static fn (array $names): string => implode('/', $names));

        return $folder === $root
            || (self::isOtherSpelling($folder, $root) && self::isSameNode(@stat($folder), @stat($root))) ? $file : null;
    }

    /**
     * A path for another program, which must inherit the descriptor under the same number. Each open of
     * it starts at the beginning of the file. The name has the file's extension, because demuxers judge
     * by it. PHP's own functions follow the links of a path themselves and arrive at the file's name.
     */
    public function path(): string
    {
        $descriptor = '/proc/self/fd/' . $this->descriptor;
        if ($this->extension === '') {
            return $descriptor;
        }
        $user = stat('/proc/self')['uid'] ?? throw new RuntimeException('The process has no user.');
        $directory = sys_get_temp_dir() . '/baander-opened-files-' . $user;
        if (!is_dir($directory) && !@mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('The directory %s cannot be created.', $directory));
        }
        $owner = lstat($directory);
        if ($owner === false || $owner['uid'] !== $user || ($owner['mode'] & self::TYPE_MASK) !== 0o040000 || ($owner['mode'] & 0o022) !== 0) {
            throw new RuntimeException(sprintf('The directory %s belongs to somebody else.', $directory));
        }
        $name = sprintf('%s/%d.%s', $directory, $this->descriptor, $this->extension);
        // Every process of the user can share the link, because each resolves `self` to itself.
        if (!@symlink($descriptor, $name) && @readlink($name) !== $descriptor) {
            throw new RuntimeException(sprintf('The link %s cannot be created.', $name));
        }

        return $name;
    }

    /** The whole file, or null when it holds more bytes than the limit or cannot be read. */
    public function contents(int $maxBytes): ?string
    {
        if ($this->size > $maxBytes) {
            return null;
        }
        // The file can grow after it was opened.
        $contents = stream_get_contents($this->stream, $maxBytes + 1, 0);

        return $contents === false || strlen($contents) > $maxBytes ? null : $contents;
    }

    /** The first bytes of the file; fewer when it is shorter. */
    public function head(int $bytes): string
    {
        return (string) stream_get_contents($this->stream, $bytes, 0);
    }

    /** The digest of the whole file, or null when it cannot be read to its end. */
    public function hash(string $algorithm): ?string
    {
        $context = hash_init($algorithm);

        return rewind($this->stream) && @hash_update_stream($context, $this->stream) >= $this->size
            ? hash_final($context)
            : null;
    }

    private static function open(string $path): ?self
    {
        // A path that is not absolute could name a URL.
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            return null;
        }
        // Without O_NONBLOCK the open of a FIFO waits for a writer.
        $stream = @fopen($path, 'rbn');
        $status = $stream === false ? false : fstat($stream);
        if ($status === false || ($status['mode'] & self::TYPE_MASK) !== self::REGULAR) {
            return null;
        }
        $found = self::descriptor($stream);
        if ($found === null) {
            return null;
        }
        [$descriptor, $place] = $found;
        // A program that replaces a file, such as a tag editor, can do so between the open and this look.
        if (str_ends_with($place, self::UNLINKED) && (fstat($stream)['nlink'] ?? 1) === 0) {
            $place = substr($place, 0, -strlen(self::UNLINKED));
        }

        return new self(
            $stream,
            $descriptor,
            $place,
            $status['size'],
            $status['mtime'],
            strtolower(preg_match('/\.([A-Za-z0-9]{1,8})$/D', $path, $extension) === 1 ? $extension[1] : ''),
        );
    }

    /**
     * PHP does not tell the number of a stream's descriptor, so the position in the file marks it.
     * A descriptor of somebody else who opened the same file would not do: that one can close, and its
     * number then leads elsewhere.
     *
     * @param resource $stream
     *
     * @return array{int, string}|null the descriptor's number and the file's real path
     */
    private static function descriptor(mixed $stream): ?array
    {
        $mark = random_int(1, 2 ** 30);
        if (fseek($stream, $mark) !== 0) {
            return null;
        }
        $found = null;
        foreach (scandir('/proc/self/fd') ?: [] as $number) {
            $place = @readlink('/proc/self/fd/' . $number);
            if ($place !== false && str_starts_with($place, '/')
                && preg_match('/^pos:\s*' . $mark . '$/m', (string) @file_get_contents('/proc/self/fdinfo/' . $number)) === 1) {
                $found = [(int) $number, $place];
                break;
            }
        }

        return rewind($stream) ? $found : null;
    }

    /**
     * On a drive that ignores letter case, the kernel names a file as whoever looked it up first
     * spelled it. On any other drive the two names can lead to two files, so the caller compares those.
     */
    private static function isOtherSpelling(string $place, string $path): bool
    {
        return mb_check_encoding([$place, $path], 'UTF-8') && mb_strtolower($place) === mb_strtolower($path);
    }

    /**
     * @param array<int|string, int>|false $one
     * @param array<int|string, int>|false $other
     */
    private static function isSameNode(array|false $one, array|false $other): bool
    {
        return $one !== false && $other !== false && $one['dev'] === $other['dev'] && $one['ino'] === $other['ino'];
    }
}
