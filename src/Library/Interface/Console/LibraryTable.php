<?php

declare(strict_types=1);

namespace App\Library\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Style\SymfonyStyle;

/** How the `app:library:*` commands print a library, from the API's LibraryResource. */
final class LibraryTable
{
    public const array LIST_HEADERS = ['Name', 'Slug', 'Type', 'Path', 'Scan status', 'Last scan', 'Public ID'];

    /**
     * @param array<string, mixed> $library a LibraryResource
     *
     * @return list<mixed>
     */
    public static function row(array $library): array
    {
        return [
            $library['name'],
            $library['slug'],
            $library['type'],
            $library['path'],
            $library['scanStatus'] ?? '-',
            $library['lastScan'] ?? 'never',
            $library['publicId'],
        ];
    }

    /** @param array<string, mixed> $library a LibraryResource */
    public static function details(SymfonyStyle $io, array $library): void
    {
        $io->horizontalTable(
            ['Public ID', 'Name', 'Slug', 'Path', 'Type', 'Filesystem', 'Kept by Bånder', 'Sort order', 'Scan status', 'Last scan', 'Created', 'Updated'],
            TerminalText::literalRows([[
                $library['publicId'],
                $library['name'],
                $library['slug'],
                $library['path'],
                $library['type'],
                $library['filesystemType'],
                AdminCommandSupport::yesNo($library['kept']),
                (string) $library['sortOrder'],
                $library['scanStatus'] ?? '-',
                $library['lastScan'] ?? 'never',
                $library['createdAt'],
                $library['updatedAt'],
            ]]),
        );
    }
}
