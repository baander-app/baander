<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

/** A file system on which every file takes so many bytes and no more. */
final class FullDisk
{
    public const int BYTES = 100;

    /** @var resource|null */
    public mixed $context = null;

    private int $written = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $taken = min(strlen($data), self::BYTES - $this->written);
        $this->written += $taken;

        return $taken;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }
}
