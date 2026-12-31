<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Interface\Resource\AdministeredBookResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use App\Shared\Interface\Request\PageNumberPagination;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/** What the `app:book:*` commands share: pages, and printing a book. */
final class BookConsole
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

    /**
     * @param array<string, mixed> $book a BookResource
     *
     * @return string such as "Havnen, 2"
     */
    public static function series(array $book): string
    {
        return implode(', ', array_filter([$book['series'], $book['seriesNumber']], is_string(...))) ?: '-';
    }

    /**
     * Prints a book with its files, or with `--json` the API's `data` object.
     *
     * @throws BooksNotFoundException
     */
    public static function book(InputInterface $input, SymfonyStyle $io, BookCatalogReadInterface $catalog, PublicId $id): int
    {
        $data = AdministeredBookResource::from($catalog->administered($id) ?? throw BooksNotFoundException::book($id));
        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $data);
        }

        $io->definitionList(
            ['Title' => TerminalText::literal($data['title'])],
            ['Authors' => TerminalText::literal(implode(', ', $data['authors']) ?: '-')],
            ['Series' => TerminalText::literal(self::series($data))],
            ['Year' => TerminalText::literal((string) ($data['year'] ?? '-'))],
            ['Publisher' => TerminalText::literal($data['publisher'] ?? '-')],
            ['Language' => TerminalText::literal($data['language'] ?? '-')],
            ['State' => TerminalText::literal($data['state'])],
            ['Corrected' => TerminalText::literal(implode(', ', $data['corrected']) ?: '-')],
            ['Public ID' => TerminalText::literal($data['publicId'])],
        );
        $files = array_map(static fn (array $file): array => [
            $file['path'],
            $file['state'],
            $file['size'],
            $file['characterCount'],
            AdminCommandSupport::yesNo($file['available']),
            $file['publicId'],
        ], $data['files']);
        $io->table(['File', 'State', 'Size', 'Characters', 'File is there', 'Public ID'], TerminalText::literalRows($files));

        return Command::SUCCESS;
    }
}
