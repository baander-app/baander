<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Command\SeparateBookFileCommand;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/books/{publicId}/separate. */
#[AsCommand(
    name: 'app:book:separate',
    description: 'Make a file of a book a book of its own.',
)]
final class BookSeparateCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly BookCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('book', InputArgument::REQUIRED, 'The public ID of the book')
            ->addArgument('file', InputArgument::REQUIRED, 'The public ID of the file, from app:book:list --book');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $separated = $this->support->dispatch(new SeparateBookFileCommand(
                AdminCommandSupport::publicId($input->getArgument('book'), 'The book'),
                AdminCommandSupport::publicId($input->getArgument('file'), 'The file'),
            ));
            assert($separated instanceof PublicId);

            return BookConsole::book($input, $io, $this->catalog, $separated);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
