<?php

declare(strict_types=1);

namespace App\Party\Interface\Console;

use App\Party\Application\Command\PurgeEndedPartiesCommand;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Runs the daily party purge now, in this process, recorded in the job monitor. It deletes
 * only what the scheduled run would, so it asks for no confirmation.
 */
#[AsCommand(
    name: 'app:party:purge',
    description: 'Delete the parties outside party rooms that ended 30 or more days ago, as the daily scheduled job does.',
)]
final class PartyPurgeCommand extends Command
{
    public function __construct(
        private readonly JobMonitorAdministrationInterface $jobMonitor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Runs the same purge as the daily scheduled job. A party's recap is readable for
            30 days after the party ends; after that the party is deleted with its queue,
            participations, invitations, bars, join requests and events. Running parties are
            never deleted, and neither are the parties of a party room, which keeps their
            recaps until the room is deleted.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $run = $this->jobMonitor->runInline(new PurgeEndedPartiesCommand());
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        $io->success(sprintf('%s Job ID: %s', is_string($run->result) ? $run->result : 'The purge finished.', $run->jobId));

        return Command::SUCCESS;
    }
}
