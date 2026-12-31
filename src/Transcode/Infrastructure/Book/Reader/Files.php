<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;

/** The files of a book by their names. What was unpacked of them lies in two folders under their numbers in the archive. */
final class Files
{
    public const string LIST = 'entries';
    public const string TEXTS = 'texts';
    public const string HEADS = 'heads';

    /** A longer file is cut there by the unpacking, which leaves it one byte too long. */
    public const int TEXT_BYTES = 4 * 1024 ** 2;

    /** Enough to tell a picture or a font by. */
    public const int HEAD_BYTES = 64;

    /** @var array<string, int> */
    private array $numbers = [];

    /** @var array<string, string> the name by its form without capitals */
    private array $folded = [];

    /** @var array<int, int> the bytes that the archive gives a file, by its number; -1 where it does not say them */
    private array $sizes = [];

    public function __construct(private readonly string $directory)
    {
        foreach (explode("\n", (string) file_get_contents($directory . '/' . self::LIST), -1) as $line) {
            [$number, $size, $name] = explode(' ', $line, 3);
            $this->sizes[(int) $number] = (int) $size;
            $name = mb_scrub((string) hex2bin($name), 'UTF-8');
            $name = ltrim(str_replace('\\', '/', $name), '/');
            $this->numbers[$name] ??= (int) $number;
            $this->folded[mb_strtolower($name, 'UTF-8')] ??= $name;
        }
    }

    /** The name in the archive of the file that an address means, or of one that differs in capitals alone. */
    public function find(Address $address): ?string
    {
        foreach ($address->files as $name) {
            if (isset($this->numbers[$name])) {
                return $name;
            }
        }
        foreach ($address->files as $name) {
            $folded = mb_strtolower(mb_scrub($name, 'UTF-8'), 'UTF-8');
            if (isset($this->folded[$folded])) {
                return $this->folded[$folded];
            }
        }

        return null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->numbers));
    }

    public function number(string $name): int
    {
        return $this->numbers[$name];
    }

    /** Null for a file that was not unpacked, because it is none that holds text. */
    public function text(string $name): ?string
    {
        $file = $this->directory . '/' . self::TEXTS . '/' . $this->numbers[$name];
        if (!is_file($file)) {
            return null;
        }
        if (filesize($file) > self::TEXT_BYTES) {
            throw new UnreadableBookException(ReaderOutcome::LimitReached, 'a document is too large');
        }

        return (string) file_get_contents($file);
    }

    /** Whether text() gives the file: one that was unpacked and is no longer than a document may be. */
    public function isText(string $name): bool
    {
        $file = $this->directory . '/' . self::TEXTS . '/' . $this->numbers[$name];

        return is_file($file) && filesize($file) <= self::TEXT_BYTES;
    }

    /** Whether a document was unpacked to its end, or to where every document is cut. */
    public function isWhole(string $name): bool
    {
        $number = $this->numbers[$name];
        $file = $this->directory . '/' . self::TEXTS . '/' . $number;

        return is_file($file) && filesize($file) >= min($this->sizes[$number], self::TEXT_BYTES + 1);
    }

    /** The first bytes of a file, whether it holds text or not. */
    public function head(string $name): string
    {
        $file = '/' . $this->numbers[$name];
        $folder = is_file($this->directory . '/' . self::HEADS . $file) ? self::HEADS : self::TEXTS;

        return (string) @file_get_contents($this->directory . '/' . $folder . $file, length: self::HEAD_BYTES);
    }
}
