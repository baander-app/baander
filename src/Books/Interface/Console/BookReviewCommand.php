<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Interface\Resource\BookReviewResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of GET /api/admin/books/review. */
#[AsCommand(
    name: 'app:book:review',
    description: 'List books that cannot be opened, that have no author, or that are one edition with different texts.',
)]
final class BookReviewCommand extends Command
{
    public function __construct(private readonly BookCatalogReadInterface $catalog)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        BookConsole::addPageOptions($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $reviews = $this->catalog->reviews(BookConsole::page($input));
            $items = BookReviewResource::collection($reviews->getItems()) |> array_values(...);
            $code = AdminCommandSupport::list(
                $input,
                $io,
                $items,
                ['Reason', 'Title', 'File', 'Book', 'Other book'],
                static fn (array $item): array => [
                    $item['reason'],
                    $item['book']['title'],
                    $item['file']['path'],
                    $item['book']['publicId'],
                    $item['other']['publicId'] ?? '-',
                ],
                'No book needs a look.',
            );
            BookConsole::total($input, $io, count($items), $reviews->getTotal());

            return $code;
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
