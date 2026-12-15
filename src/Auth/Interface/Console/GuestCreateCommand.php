<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Interface\Resource\GuestSetupLinkResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** The CLI counterpart of POST /api/admin/users/guests. */
#[AsCommand(
    name: 'app:user:guest:create',
    description: 'Create a guest account and print its setup link.',
)]
final class GuestCreateCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'The guest\'s display name')
            ->addArgument('expiry', InputArgument::REQUIRED, 'How long the account lasts: day, week, month or never')
            ->addOption('library', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Public ID or slug of a library the guest may see; repeat for more');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var list<string> $libraries */
        $libraries = $input->getOption('library');

        try {
            $command = CreateGuestAccountCommand::fromInput(trim((string) $input->getArgument('name')), (string) $input->getArgument('expiry'), $libraries);
            $link = GuestSetupLinkResource::from($this->support->dispatch($command));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $link);
        }

        sprintf('Guest account "%s" created. Its setup link works once, until %s:', $link['user']['name'], $link['setupLinkExpiresAt']) |> TerminalText::clean(...) |> $io->success(...);
        $io->writeln(TerminalText::clean($link['setupUrl']), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
