<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\File;

/**
 * A file that a SwooleBinaryFileResponse sends from an open stream. Its name may lead to another file
 * by then, so size, times and content come from the stream, and the path only names the file.
 */
final class OpenFile extends File
{
    /** @var array{size: int, mtime: int, ...} */
    private readonly array $status;

    /** @param resource $stream a seekable stream of a regular file, which nobody else reads or closes */
    public function __construct(public readonly mixed $stream, string $path)
    {
        parent::__construct($path, checkPath: false);
        $status = is_resource($stream) ? fstat($stream) : false;
        $this->status = $status === false ? throw new InvalidArgumentException('An open file needs an open stream.') : $status;
    }

    public function getSize(): int
    {
        return $this->status['size'];
    }

    public function getMTime(): int
    {
        return $this->status['mtime'];
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function isFile(): bool
    {
        return true;
    }

    /** The sender names the media type: guessing it would open the file by its name. */
    public function getMimeType(): ?string
    {
        return null;
    }
}
