<?php

declare(strict_types=1);

namespace App\Shared\Interface\Console;

use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Interface\Resource\JobMonitorResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of GET /api/monitor/jobs/{jobId}.
 */
#[AsCommand(
    name: 'app:monitor:job:show',
    description: 'Show one background job: its status, attempts, timing and error class.',
)]
final class MonitorJobShowCommand extends Command
{
    public function __construct(
        private readonly JobMonitorAdministrationInterface $jobMonitor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('jobId', InputArgument::REQUIRED, 'The job ID, as app:monitor:jobs lists it');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $job = JobMonitorResource::detail($this->jobMonitor->job((string) $input->getArgument('jobId')));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $job);
        }

        $io->definitionList(
            ['Job ID' => TerminalText::literal($job['jobId'])],
            ['Type' => TerminalText::literal($job['name'] ?? '-')],
            ['Queue' => TerminalText::literal($job['queue'] ?? '-')],
            ['Status' => TerminalText::literal($job['status'])],
            ['Progress' => $job['progress'] === null ? '-' : TerminalText::literal($job['progress'] . '%')],
            ['Attempt' => TerminalText::literal((string) $job['attempt'])],
            ['Retried' => AdminCommandSupport::yesNo($job['retried'] === true)],
            ['Cancellable' => AdminCommandSupport::yesNo($job['cancellable'] === true)],
            ['Created' => TerminalText::literal($job['createdAt'])],
            ['Started' => TerminalText::literal($job['startedAt'] ?? '-')],
            ['Finished' => TerminalText::literal($job['finishedAt'] ?? '-')],
            ['Duration' => $job['duration'] === null ? '-' : sprintf('%.3f s', $job['duration']) |> TerminalText::literal(...)],
            ['Error class' => TerminalText::literal($job['exceptionClass'] ?? '-')],
        );

        return Command::SUCCESS;
    }
}
