<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Filesystem;

use App\Shared\Application\Service\OpenedFile;
use WeakReference;

/**
 * Lets PHP code that takes a path read an opened file. No path of the file system serves for that:
 * PHP follows the links of a path itself before it opens it, those in /proc/self/fd included, and
 * so arrives at the file's name again.
 *
 * @see https://www.php.net/manual/en/class.streamwrapper.php
 */
final class OpenedFileStream
{
    private const string SCHEME = 'opened-file';

    /** @var array<int, WeakReference<OpenedFile>> by object id */
    private static array $files = [];

    /** @var resource|null set by PHP */
    public $context;
    private OpenedFile $file;
    private int $position = 0;
    /** The file can shrink after it was opened, so its size alone does not say where it ends. */
    private bool $ended = false;

    /** A URL that ends in the file's real path. It works for as long as the opened file is referenced. */
    public static function url(OpenedFile $file): string
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        self::$files = array_filter(self::$files, static fn (WeakReference $known): bool => $known->get() !== null);
        self::$files[spl_object_id($file)] = WeakReference::create($file);

        return sprintf('%s://%d%s', self::SCHEME, spl_object_id($file), $file->place);
    }

    public function stream_open(string $url, string $mode, int $options, ?string &$openedPath): bool
    {
        $file = self::find($url);
        if ($file === null || !in_array($mode, ['r', 'rb'], true)) {
            return false;
        }
        $this->file = $file;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        $bytes = stream_get_contents($this->file->stream, $count, $this->position);
        $this->position += strlen((string) $bytes);
        $this->ended = (string) $bytes === '';

        return $bytes;
    }

    public function stream_eof(): bool
    {
        return $this->ended || $this->position >= $this->file->size;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $position = $offset + match ($whence) {
            SEEK_CUR => $this->position,
            SEEK_END => $this->file->size,
            default => 0,
        };
        if ($position < 0) {
            return false;
        }
        $this->position = $position;
        $this->ended = false;

        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return self::status($this->file);
    }

    /** @return array<string, int>|false */
    public function url_stat(string $url): array|false
    {
        $file = self::find($url);

        return $file === null ? false : self::status($file);
    }

    private static function find(string $url): ?OpenedFile
    {
        return preg_match('~^' . self::SCHEME . '://(\d+)/~', $url, $id) === 1 ? (self::$files[(int) $id[1]] ?? null)?->get() : null;
    }

    /**
     * The file is open for reading already, whoever its mode or an access list admits.
     *
     * @return array<string, int>
     */
    private static function status(OpenedFile $file): array
    {
        return ['mode' => 0o100444, 'size' => $file->size, 'mtime' => $file->modifiedAt, 'nlink' => 1];
    }
}
