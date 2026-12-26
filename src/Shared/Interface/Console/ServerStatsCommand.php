<?php

declare(strict_types=1);

namespace App\Shared\Interface\Console;

use App\Shared\Application\Port\ServerDiagnosticsInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * The CLI counterpart of GET /api/debug/stats.
 */
#[AsCommand(
    name: 'app:server:stats',
    description: 'Show memory, process and coroutine figures of every web server worker, with the shared Redis and database figures.',
)]
final class ServerStatsCommand extends Command
{
    public function __construct(
        private readonly ServerDiagnosticsInterface $diagnostics,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $stats = $this->diagnostics->stats();
        } catch (Throwable $e) {
            return AdminCommandSupport::fail($io, $e);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            AdminCommandSupport::json($io, $stats);

            return ServerWorkerReport::finish($io, $stats['missing_workers'], $stats['worker_errors']);
        }

        $io->section('Workers');
        $io->table(
            ['Worker', 'PID', 'Requests', 'Memory (MB)', 'Peak (MB)', 'Real (MB)', 'Real peak (MB)', 'Coroutines', 'Coroutine peak'],
            array_map(static fn (array $worker): array => [
                $worker['worker_id'],
                self::value($worker, 'process', 'pid'),
                self::value($worker, 'requests', 'received'),
                self::value($worker, 'memory', 'usage'),
                self::value($worker, 'memory', 'peak'),
                self::value($worker, 'memory', 'real'),
                self::value($worker, 'memory', 'real_peak'),
                self::value($worker, 'coroutines', 'coroutine_num'),
                self::value($worker, 'coroutines', 'coroutine_peak_num'),
            ], $stats['workers']) |> TerminalText::literalRows(...),
        );

        $io->section('Redis');
        $redis = $stats['redis'];
        if (($redis['connected'] ?? false) !== true) {
            $io->text(sprintf('Disconnected: %s', ServerWorkerReport::scalar($redis['error'] ?? 'unknown error') |> TerminalText::literal(...)));
        } else {
            $io->definitionList(
                ['Ping' => ($redis['ping'] ?? false) === true ? 'PONG' : 'failed'],
                ['DB size' => ServerWorkerReport::scalar($redis['db_size'] ?? null) |> TerminalText::literal(...)],
                ['Connected clients' => ServerWorkerReport::scalar($redis['connected_clients'] ?? null) |> TerminalText::literal(...)],
                ['Used memory (MB)' => ServerWorkerReport::scalar($redis['used_memory'] ?? null) |> TerminalText::literal(...)],
                ['Max memory (MB)' => ServerWorkerReport::scalar($redis['maxmemory'] ?? null) |> TerminalText::literal(...)],
            );
        }

        $io->section('Database');
        $database = $stats['database'];
        if (($database['connected'] ?? false) !== true) {
            $io->text(sprintf('Disconnected: %s', ServerWorkerReport::scalar($database['error'] ?? 'unknown error') |> TerminalText::literal(...)));
        } else {
            $io->definitionList(
                ['Deadlocks' => ServerWorkerReport::scalar($database['deadlocks'] ?? null) |> TerminalText::literal(...)],
                ['Transactions' => ServerWorkerReport::scalar($database['transactions'] ?? null) |> TerminalText::literal(...)],
                ['Counting since' => ServerWorkerReport::scalar($database['stats_reset'] ?? 'no reset recorded') |> TerminalText::literal(...)],
            );
        }

        return ServerWorkerReport::finish($io, $stats['missing_workers'], $stats['worker_errors']);
    }

    /** @param array<string, mixed> $worker */
    private static function value(array $worker, string $group, string $key): string
    {
        $values = $worker[$group] ?? null;

        return ServerWorkerReport::scalar(is_array($values) ? ($values[$key] ?? null) : null);
    }
}
