<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Interface\Console\AdminCommandSupport;
use App\SpokenAudio\Application\Command\BookChange;
use App\SpokenAudio\Application\Command\CorrectBookCommand;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/audiobooks/{publicId}. */
#[AsCommand(
    name: 'app:audiobook:correct',
    description: 'Correct the title, people, series, year or description of an audiobook for good.',
)]
final class AudiobookCorrectCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly AudiobookCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('book', InputArgument::REQUIRED, 'The public ID of the audiobook')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The title')
            ->addOption('subtitle', null, InputOption::VALUE_REQUIRED, 'The subtitle; empty for none')
            ->addOption('author', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'An author; repeat it for several, empty for none')
            ->addOption('narrator', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A narrator; repeat it for several, empty for none')
            ->addOption('series', null, InputOption::VALUE_REQUIRED, 'The series; empty for none')
            ->addOption('series-place', null, InputOption::VALUE_REQUIRED, 'The place in the series, such as 2 or 2.5; empty for none')
            ->addOption('year', null, InputOption::VALUE_REQUIRED, 'The year of publication; empty for none')
            ->addOption('publisher', null, InputOption::VALUE_REQUIRED, 'The publisher; empty for none')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'The description; empty for none');
        AdminCommandSupport::addJsonOption($this);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('book'), 'The audiobook');
            $this->support->dispatch(new CorrectBookCommand($id, self::change($input)));

            return AudiobookConsole::book($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** An option left out leaves its field alone, and an empty one empties it. */
    private static function change(InputInterface $input): BookChange
    {
        $fields = [];
        foreach (['title', 'subtitle', 'series', 'publisher', 'description'] as $field) {
            $fields[$field] = AdminCommandSupport::stringOption($input, $field);
        }
        $fields['seriesPlace'] = AdminCommandSupport::stringOption($input, 'series-place');
        $fields = array_filter($fields, is_string(...));
        foreach (['author' => 'authors', 'narrator' => 'narrators'] as $option => $field) {
            if ($input->getOption($option) !== []) {
                $fields[$field] = $input->getOption($option);
            }
        }
        $year = AdminCommandSupport::stringOption($input, 'year');
        if ($year !== null) {
            $fields['year'] = $year === '' ? null : AdminCommandSupport::integerOption($input, 'year');
        }

        return new BookChange($fields);
    }
}
