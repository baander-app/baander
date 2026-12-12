<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\ExtendGuestAccountCommand;
use App\Auth\Interface\Resource\AdminUserResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/users/{id}/extend. */
#[AsCommand(
    name: 'app:user:guest:extend',
    description: 'Give a guest account more time.',
)]
final class GuestExtendCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('identifier', InputArgument::REQUIRED, 'Guest email or public ID')
            ->addArgument('expiry', InputArgument::REQUIRED, 'How much longer, counted from the later of now and the current expiry: day, week, month, or never to remove the expiry');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $identifier = (string) $input->getArgument('identifier');

        try {
            $command = ExtendGuestAccountCommand::fromInput($identifier, (string) $input->getArgument('expiry'));
            $user = AdminUserResource::from($this->support->dispatch($command));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $user);
        }

        $io->success($user['guestExpiresAt'] === null
            ? sprintf('Guest account "%s" no longer expires.', $identifier)
            : sprintf('Guest account "%s" now expires at %s.', $identifier, $user['guestExpiresAt']));

        return Command::SUCCESS;
    }
}
