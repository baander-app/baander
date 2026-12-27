<?php

declare(strict_types=1);

namespace App\Shared\Interface\Http;

use App\Shared\Application\Service\OpenedFile;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\OpenFile;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;

/**
 * Answers with a file of a library. The answer is sent from the descriptor opened here, so a file
 * that somebody swaps for a link meanwhile changes nothing.
 */
final class LibraryFileResponse
{
    /**
     * @param string $resolvedPath the real path the library resolved
     *
     * @return SwooleBinaryFileResponse|null null when no readable regular file lies at the path any more
     */
    public static function open(string $resolvedPath): ?SwooleBinaryFileResponse
    {
        $file = OpenedFile::at($resolvedPath);

        return $file === null ? null : new SwooleBinaryFileResponse(new OpenFile($file->stream, $resolvedPath));
    }
}
