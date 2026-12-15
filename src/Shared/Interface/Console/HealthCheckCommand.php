<?php

declare(strict_types=1);

namespace App\Shared\Interface\Console;

use App\Shared\Infrastructure\Health\HealthCheckResult;
use App\Shared\Infrastructure\Health\HealthCheckService;
use App\Shared\Infrastructure\Health\HealthStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The CLI counterpart of GET /api/debug/health. Its exit code decides on the components GET /ready
 * checks, PostgreSQL and Redis; the web image's container health check asks the running server's
 * /ready instead of starting this command.
 */
#[AsCommand(
    name: 'app:health:check',
    description: 'Check the health of all system components.',
)]
final class HealthCheckCommand extends Command
{
    public function __construct(
        private readonly HealthCheckService $healthCheckService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $results = $this->healthCheckService->check();

        /** @var list<string> $unhealthyElsewhere */
        $unhealthyElsewhere = [];
        foreach ($results as $result) {
            if ($result->status === HealthStatus::Unhealthy && !HealthCheckService::affectsContainerHealth($result)) {
                $unhealthyElsewhere[] = $result->component;
            }
        }

        $io->table(['Component', 'Status', 'Latency', 'Details'], array_map(static fn (HealthCheckResult $result): array => [
            TerminalText::literal($result->component),
            match ($result->status->value) {
                'healthy' => '<info>OK</info>',
                'not_available' => '<comment>N/A</comment>',
                default => '<error>FAIL</error>',
            },
            sprintf('%.2f ms', $result->responseTimeMs),
            self::details($result) |> TerminalText::literal(...),
        ], $results));

        if ($unhealthyElsewhere !== []) {
            sprintf(
                'Unhealthy but not counted toward this container: %s.',
                implode(', ', $unhealthyElsewhere),
            ) |> $io->warning(...);
        }

        if (HealthCheckService::containerHealthy($results)) {
            $io->success('This container is healthy.');

            return Command::SUCCESS;
        }

        $io->error('One or more components are unhealthy.');

        return Command::FAILURE;
    }

    private static function details(HealthCheckResult $result): string
    {
        $details = [];
        foreach ($result->details as $key => $value) {
            $details[] = sprintf('%s=%s', $key, is_scalar($value) ? (string) $value : json_encode($value));
        }

        return implode(', ', $details);
    }
}
