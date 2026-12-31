<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Command\JoinBooksCommand;
use App\Books\Application\Exception\BooksNotFoundException;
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

/** The CLI counterpart of POST /api/admin/books/{publicId}/join. */
#[AsCommand(
    name: 'app:book:join',
    description: 'Join two books that are one, with their files, places and marks.',
)]
final class BookJoinCommand extends Command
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
            ->addArgument('book', InputArgument::REQUIRED, 'The public ID of the book that stays')
            ->addArgument('joined', InputArgument::REQUIRED, 'The public ID of the book to join into it and remove');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $book = AdminCommandSupport::publicId($input->getArgument('book'), 'The book');
            $joined = AdminCommandSupport::publicId($input->getArgument('joined'), 'The joined book');
            $refused = AdminCommandSupport::confirm($input, $io, sprintf(
                'Join %s into %s? Its files, places and marks move, and it is removed.',
                $this->name($joined),
                $this->name($book),
            ));
            if ($refused !== null) {
                return $refused;
            }
            $this->support->dispatch(new JoinBooksCommand($book, $joined));

            return BookConsole::book($input, $io, $this->catalog, $book);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    private function name(PublicId $id): string
    {
        $book = $this->catalog->administered($id) ?? throw BooksNotFoundException::book($id);

        return sprintf('"%s" (%s)', $book->summary->facts->title, $id->toString());
    }
}
