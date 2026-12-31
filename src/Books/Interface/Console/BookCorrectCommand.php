<?php

declare(strict_types=1);

namespace App\Books\Interface\Console;

use App\Books\Application\Command\BookChange;
use App\Books\Application\Command\CorrectBookCommand;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/books/{publicId}. */
#[AsCommand(
    name: 'app:book:correct',
    description: 'Correct the title, the authors or the series of a book for good.',
)]
final class BookCorrectCommand extends Command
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
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The title')
            ->addOption('author', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'An author; repeat it for several, empty for none')
            ->addOption('series', null, InputOption::VALUE_REQUIRED, 'The series; empty for none')
            ->addOption('series-number', null, InputOption::VALUE_REQUIRED, 'The number in the series, such as 2 or 2.5; empty for none');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('book'), 'The book');
            $this->support->dispatch(new CorrectBookCommand($id, self::change($input)));

            return BookConsole::book($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** An option left out leaves its field alone, and an empty one empties it. */
    private static function change(InputInterface $input): BookChange
    {
        $fields = array_filter([
            'title' => AdminCommandSupport::stringOption($input, 'title'),
            'series' => AdminCommandSupport::stringOption($input, 'series'),
            'seriesNumber' => AdminCommandSupport::stringOption($input, 'series-number'),
        ], is_string(...));
        if ($input->getOption('author') !== []) {
            $fields['authors'] = $input->getOption('author');
        }

        return new BookChange($fields);
    }
}
