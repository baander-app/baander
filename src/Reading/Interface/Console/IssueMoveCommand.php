<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\CorrectIssueCommand;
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

/** The CLI counterpart of PATCH /api/admin/reading/issues/{publicId}, for the title of the issue. */
#[AsCommand(
    name: 'app:reading:issue:move',
    description: 'Move an issue to another title of its library for good.',
)]
final class IssueMoveCommand extends Command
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
            ->addArgument('publication', InputArgument::OPTIONAL, 'The public ID of the publication to move it to')
            ->addOption('new-title', null, InputOption::VALUE_REQUIRED, 'Move it to a title that does not exist yet, in place of an existing publication');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = AdminCommandSupport::publicId($input->getArgument('issue'), 'The issue');
            $publication = $input->getArgument('publication');
            $newTitle = AdminCommandSupport::stringOption($input, 'new-title');
            if ($publication === null && $newTitle === null) {
                throw new InvalidInputException('Name the publication to move the issue to, or give --new-title.');
            }
            $this->support->dispatch(new CorrectIssueCommand(
                issue: $id,
                publication: $publication === null ? null : AdminCommandSupport::publicId($publication, 'The publication'),
                newPublicationTitle: $newTitle,
            ));

            return ReadingConsole::issue($input, $io, $this->catalog, $id);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
