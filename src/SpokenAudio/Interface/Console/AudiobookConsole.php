<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use App\Shared\Interface\Request\PageNumberPagination;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\AdministeredAudiobookResource;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/** What the `app:audiobook:*` commands share: pages, and printing a book. */
final class AudiobookConsole
{
    private const int MAXIMUM_LIMIT = 100;

    public static function addPageOptions(Command $command): void
    {
        $command
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'The page of the list, counted from 1', '1')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Rows per page, between 1 and 100', '50');
    }

    /** @throws InvalidInputException */
    public static function page(InputInterface $input, string $query = ''): SearchOptions
    {
        try {
            $page = new PageNumberPagination(
                AdminCommandSupport::integerOption($input, 'page') ?? 1,
                AdminCommandSupport::integerOption($input, 'limit') ?? 50,
            );
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('--page and --limit count from 1.', previous: $error);
        }
        if ($page->limit > self::MAXIMUM_LIMIT) {
            throw new InvalidInputException(sprintf('--limit must be between 1 and %d.', self::MAXIMUM_LIMIT));
        }

        return SearchOptions::create($query, $page->limit, $page->offset);
    }

    /** Tells how many rows a list has when it does not show all of them. */
    public static function total(InputInterface $input, SymfonyStyle $io, int $shown, int $total): void
    {
        if ($shown < $total && !AdminCommandSupport::wantsJson($input)) {
            $io->text(sprintf('%d of %d rows; read on with --page.', $shown, $total));
        }
    }

    /** @return string such as "11:05:09" */
    public static function duration(int $milliseconds): string
    {
        $seconds = intdiv($milliseconds, 1000);

        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    /** @param array<string, mixed> $book an AudiobookSummaryResource */
    public static function series(array $book): string
    {
        return $book['series'] === null ? '-' : $book['series'] . ($book['seriesPlace'] === null ? '' : ' ' . $book['seriesPlace']);
    }

    /**
     * Prints a book with its files, or with `--json` the API's `data` object.
     *
     * @throws AudiobookNotFoundException
     */
    public static function book(InputInterface $input, SymfonyStyle $io, AudiobookCatalogReadInterface $catalog, PublicId $id): int
    {
        $data = AdministeredAudiobookResource::from($catalog->book($id) ?? throw AudiobookNotFoundException::book($id));
        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $data);
        }

        $io->definitionList(
            ['Title' => TerminalText::literal($data['title'] . ($data['subtitle'] === null ? '' : ': ' . $data['subtitle']))],
            ['Authors' => TerminalText::literal(implode(', ', $data['authors']) ?: '-')],
            ['Narrators' => TerminalText::literal(implode(', ', $data['narrators']) ?: '-')],
            ['Series' => TerminalText::literal(self::series($data))],
            ['Year' => TerminalText::literal((string) ($data['year'] ?? '-'))],
            ['Length' => TerminalText::literal(self::duration($data['durationMs']))],
            ['Chapters' => count($data['chapters'])],
            ['Corrected' => TerminalText::literal(implode(', ', $data['corrected']) ?: '-')],
            ['Public ID' => TerminalText::literal($data['publicId'])],
        );
        $files = array_map(static fn (array $file): array => [
            $file['position'] ?? '-',
            $file['path'],
            self::duration($file['durationMs']),
            $file['condition'],
            AdminCommandSupport::yesNo($file['available']),
            $file['publicId'],
        ], $data['files']);
        $io->table(['#', 'File', 'Length', 'Condition', 'File is there', 'Public ID'], TerminalText::literalRows($files));

        return Command::SUCCESS;
    }
}
