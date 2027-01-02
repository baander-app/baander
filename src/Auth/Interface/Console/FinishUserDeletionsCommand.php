<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\FinishAccountDeletionsCommand;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:user:deletion:finish',
    description: 'Go on with the deletion of accounts that broke off.',
)]
final class FinishUserDeletionsCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Runs the same check as the scheduled job, which runs every minute. The deletion of an
            account goes in parts. One that stopped in between, for example because the server was
            stopped, is finished here once nobody has worked on it for two minutes.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $finished = $this->support->dispatch(new FinishAccountDeletionsCommand());
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        $io->success(sprintf('Finished the deletion of %d account(s).', is_int($finished) ? $finished : 0));

        return Command::SUCCESS;
    }
}
