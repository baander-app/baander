<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;

/** A file that the reader writes. One that does not take all of it ends the run: the disk is full, and the book is not to blame. */
final readonly class Output
{
    /** @var resource */
    private mixed $handle;

    public function __construct(string $file)
    {
        $handle = @fopen($file, 'xb');
        $this->handle = $handle === false ? self::refuse() : $handle;
    }

    public static function write(string $file, string $contents): void
    {
        $output = new self($file);
        $output->append($contents);
        $output->close();
    }

    public function append(string $contents): void
    {
        if (@fwrite($this->handle, $contents) !== strlen($contents)) {
            self::refuse();
        }
    }

    /** Some file systems report only here that they took nothing. */
    public function close(): void
    {
        $isWritten = @fflush($this->handle);
        if (!@fclose($this->handle) || !$isWritten) {
            self::refuse();
        }
    }

    private static function refuse(): never
    {
        throw new UnreadableBookException(ReaderOutcome::NoSpace, 'a file could not be written: ' . (error_get_last()['message'] ?? 'no reason'));
    }
}
