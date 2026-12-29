<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Command\SeparateIssueCopyCommand;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/reading/issues/{publicId}/separate. */
#[AsCommand(
    name: 'app:reading:issue:separate',
    description: 'Make a file of an issue an issue of its own.',
)]
final class IssueSeparateCommand extends Command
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
            ->addArgument('copy', InputArgument::REQUIRED, 'The public ID of the copy, from app:reading:list --issue');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $separated = $this->support->dispatch(new SeparateIssueCopyCommand(
                AdminCommandSupport::publicId($input->getArgument('issue'), 'The issue'),
                AdminCommandSupport::publicId($input->getArgument('copy'), 'The copy'),
            ));
            assert($separated instanceof PublicId);

            return ReadingConsole::issue($input, $io, $this->catalog, $separated);
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
    }
}
