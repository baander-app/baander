<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\DTO\BookFilesAddress;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Where the prepared files of a book are. The answer also sets a cookie, by which a browser gets them without a token until it expires',
    type: 'object',
    properties: [
        'url' => new OA\Schema(type: 'string', example: '/api/books/files/V1StGXR8_Z5jdHi6B-myT/5f0c0a4be1d24b7f/', description: 'A path with a slash at its end. The first section is `1.xhtml` below it, and all addresses in the files are relative'),
        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time', description: 'When the cookie expires. Ask for the address again before'),
        'revision' => new OA\Schema(type: 'string', description: 'As in the book. When the two differ, the book changed and has to be loaded again'),
    ],
    required: ['url', 'expiresAt', 'revision'],
    component: 'BookFilesAddressResource',
)]
final class BookFilesAddressResource extends AbstractResource
{
    /**
     * @param BookFilesAddress $source
     *
     * @return array{url: string, expiresAt: string, revision: string}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'url' => $source->path,
            'expiresAt' => $source->expiresAt->format(DateTimeInterface::ATOM),
            'revision' => $source->revision,
        ];
    }
}
