<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\DisableExpiredGuestAccountsCommand;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:user:guest:expire',
    description: 'Disable the guest accounts whose expiry has passed.',
)]
final class GuestExpireCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Runs the same check as the scheduled job, which runs every minute. Each expired guest
            account is disabled as app:user:disable disables an account: its sessions end, its
            WebSocket connections close, and it leaves the party it is in.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $disabled = $this->support->dispatch(new DisableExpiredGuestAccountsCommand());
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        $io->success(sprintf('Disabled %d expired guest account(s).', is_int($disabled) ? $disabled : 0));

        return Command::SUCCESS;
    }
}
