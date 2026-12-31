<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Query\BookListing;
use App\Books\Interface\Resource\BookResource;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/books/{publicId}, and the list of all books. */
#[AsCommand(
    name: 'app:book:list',
    description: 'List books, or show one with its files.',
)]
final class BookListCommand extends Command
{
    public function __construct(private readonly BookCatalogReadInterface $catalog)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('book', null, InputOption::VALUE_REQUIRED, 'Show the book with this public ID and its files')
            ->addOption('query', null, InputOption::VALUE_REQUIRED, 'Only books with these words in the title, the series or the names of authors')
            ->addOption('library', null, InputOption::VALUE_REQUIRED, 'Only books of the library with this public ID');
        BookConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $book = AdminCommandSupport::stringOption($input, 'book');

            return $book === null
                ? $this->books($input, $io)
                : BookConsole::book($input, $io, $this->catalog, AdminCommandSupport::publicId($book, '--book'));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function books(InputInterface $input, SymfonyStyle $io): int
    {
        $library = AdminCommandSupport::stringOption($input, 'library');
        $books = $this->catalog->books(
            new BookListing(
                BookConsole::page($input, AdminCommandSupport::stringOption($input, 'query') ?? ''),
                library: $library === null ? null : AdminCommandSupport::publicId($library, '--library'),
            ),
            LibraryReadScope::unrestricted(),
            member: null,
        );
        $items = BookResource::collection($books->getItems()) |> array_values(...);
        $code = AdminCommandSupport::list(
            $input,
            $io,
            $items,
            ['Title', 'Authors', 'Series', 'State', 'Public ID'],
            static fn (array $item): array => [
                $item['title'],
                implode(', ', $item['authors']) ?: '-',
                BookConsole::series($item),
                $item['state'],
                $item['publicId'],
            ],
            'No books found.',
        );
        BookConsole::total($input, $io, count($items), $books->getTotal());

        return $code;
    }
}
