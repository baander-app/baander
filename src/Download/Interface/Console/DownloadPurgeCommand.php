<?php

declare(strict_types=1);

namespace App\Download\Interface\Console;

use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Runs the download purge now, in this process, recorded in the job monitor. It removes only what
 * the scheduled run would, so it asks for no confirmation.
 */
#[AsCommand(
    name: 'app:download:purge',
    description: 'Remove the files of downloads past their grace period, of ended downloads and of directories without a download, as the scheduled job does every 15 minutes.',
)]
final class DownloadPurgeCommand extends Command
{
    public function __construct(
        private readonly JobMonitorAdministrationInterface $jobMonitor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            Runs the same purge as the scheduled job. A fetched download's file stays on the
            server for the grace period (download.grace_hours) after its device confirmed the
            fetch; the purge then removes it and the download becomes expired. A prepared file
            that no device fetched within download.unfetched_days, or whose video was deleted,
            is released. The files of cancelled, failed, released and expired downloads go,
            and so do directories in the download storage that belong to no download and have
            not changed for an hour. Files already on a device stay there.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $run = $this->jobMonitor->runInline(new PurgeDownloadsCommand());
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        $io->success(sprintf('%s Job ID: %s', is_string($run->result) ? $run->result : 'The purge finished.', $run->jobId));

        return Command::SUCCESS;
    }
}
