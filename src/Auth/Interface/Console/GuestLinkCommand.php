<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\IssueGuestSetupLinkCommand;
use App\Auth\Interface\Resource\GuestSetupLinkResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/users/{id}/setup-link. */
#[AsCommand(
    name: 'app:user:guest:link',
    description: 'Issue a new setup link for a guest account, replacing its sign-in.',
)]
final class GuestLinkCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('identifier', InputArgument::REQUIRED, 'Guest email or public ID');
        AdminCommandSupport::addForceOption($this);
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $identifier = (string) $input->getArgument('identifier');

        $notConfirmed = AdminCommandSupport::confirm($input, $io, sprintf(
            'Issue a new setup link for "%s"? Their passkeys, password and two-factor authentication are removed, they are signed out everywhere, and the earlier link stops working.',
            $identifier,
        ));
        if ($notConfirmed !== null) {
            return $notConfirmed;
        }

        try {
            $link = GuestSetupLinkResource::from($this->support->dispatch(new IssueGuestSetupLinkCommand($identifier)));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $link);
        }

        $io->success(sprintf('New setup link for "%s". It works once, until %s:', $identifier, $link['setupLinkExpiresAt']));
        $io->writeln(TerminalText::clean($link['setupUrl']), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
