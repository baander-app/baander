<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\CorrectIssueCommand;
use App\Reading\Application\Command\IssueDesignationChange;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of PATCH /api/admin/reading/issues/{publicId}, for what names the issue. */
#[AsCommand(
    name: 'app:reading:issue:correct',
    description: 'Correct the date, week, number, year or name of an issue for good.',
)]
final class IssueCorrectCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
        private readonly ReadingCatalogReadInterface $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('issue', InputArgument::REQUIRED, 'The public ID of the issue')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'The day, such as 2026-12-17, or the month, such as 2026-12; empty for none')
            ->addOption('week', null, InputOption::VALUE_REQUIRED, 'The ISO week; empty for none')
            ->addOption('number', null, InputOption::VALUE_REQUIRED, 'The issue number; empty for none')
            ->addOption('year', null, InputOption::VALUE_REQUIRED, 'The year of the week or the number; empty for none')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'The name of the story in a comic; empty for none')
            ->addOption('none', null, InputOption::VALUE_NONE, 'Confirm that the file has no date, week, number, year or name');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('issue'), 'The issue');
            $this->support->dispatch(new CorrectIssueCommand($id, self::change($input)));

            return ReadingConsole::issue($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }

    /** An option left out leaves its field alone, and an empty one empties it. */
    private static function change(InputInterface $input): IssueDesignationChange
    {
        $fields = [];
        foreach (IssueDesignationChange::FIELDS as $field) {
            $value = AdminCommandSupport::stringOption($input, $field);
            if ($value !== null) {
                $fields[$field] = match (true) {
                    $value === '' => null,
                    $field === 'date', $field === 'name' => $value,
                    default => AdminCommandSupport::integerOption($input, $field),
                };
            }
        }

        if ($input->getOption('none') === ($fields !== [])) {
            throw new InvalidInputException('Give --date, --week, --number, --year or --name, or --none alone.');
        }

        return new IssueDesignationChange($fields === [] ? array_fill_keys(IssueDesignationChange::FIELDS, null) : $fields);
    }
}
