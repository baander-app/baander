<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Support;

/** A stream of a class instead of a plain file, of which one fread() gets no more than PHP's read buffer holds. */
final class ChunkedStream
{
    private const string SCHEME = 'chunked';

    /** @var resource|null set by PHP */
    public $context;
    /** @var resource */
    private $file;

    public static function url(string $path): string
    {
        $schemes = stream_get_wrappers();
        if (!in_array(self::SCHEME, $schemes, true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        return self::SCHEME . '://' . $path;
    }

    private static function path(string $url): string
    {
        return substr($url, strlen(self::SCHEME . '://'));
    }

    public function stream_open(string $url, string $mode): bool
    {
        $file = fopen(self::path($url), $mode);
        if ($file === false) {
            return false;
        }
        $this->file = $file;

        return true;
    }

    public function stream_read(int $count): string
    {
        return (string) fread($this->file, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return feof($this->file);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->file, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->file);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->file);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $url): array|false
    {
        return stat(self::path($url));
    }
}
