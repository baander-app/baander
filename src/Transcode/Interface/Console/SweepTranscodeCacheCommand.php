<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Console;

use App\Scheduler\Domain\Model\SchedulableConsoleCommandInterface;
use App\Shared\Interface\Console\TerminalText;
use App\Transcode\Application\CommandHandler\SweepTranscodeCacheHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sweep the transcode segment cache.
 *
 * Deletes idle cache units (a video's segment directory, or a track's audio renditions) whose
 * newest file is older than the TTL (default 24h), and evicts the least recently written units
 * while the cache exceeds the size budget (default 50GB). A unit in use is always retained: a
 * video whose job is still encoding or whose session was touched within the active-playback
 * window (default 70 min), or a track whose audio rendition was written within that window.
 * It also deletes the files a dead media worker left of a disc menu session that no worker can
 * run again, whatever their age, fails the menus and titles whose worker stopped renewing its
 * lease, and deletes the disc menu sessions that ended more than a day ago. Files it cannot
 * measure or remove stay and fail the run.
 *
 * Usage:
 *   php bin/console app:transcode:cache-sweep
 *   php bin/console app:transcode:cache-sweep --dry-run
 *   php bin/console app:transcode:cache-sweep --ttl-hours=12 --max-gb=20
 */
#[AsCommand(
    name: 'app:transcode:cache-sweep',
    description: 'Sweep old transcode segment cache directories (TTL + LRU size budget).',
)]
final class SweepTranscodeCacheCommand extends Command implements SchedulableConsoleCommandInterface
{
    public function __construct(
        private readonly SweepTranscodeCacheHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'ttl-hours',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete a cache unit (a video\'s segments or a track\'s audio renditions) whose newest file is older than this many hours.',
                (string) SweepTranscodeCacheHandler::DEFAULT_TTL_HOURS,
            )
            ->addOption(
                'max-gb',
                null,
                InputOption::VALUE_REQUIRED,
                'Cache size budget in gigabytes; evict the least recently written units beyond this.',
                (string) SweepTranscodeCacheHandler::DEFAULT_MAX_GB,
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what would be deleted without deleting anything.',
            )
            ->addOption(
                'active-window-seconds',
                null,
                InputOption::VALUE_REQUIRED,
                'A session updated, or an audio rendition written, within this many seconds protects its cache unit.',
                (string) SweepTranscodeCacheHandler::DEFAULT_ACTIVE_WINDOW_SECONDS,
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $result = $this->handler->sweep([
            'ttl_hours' => (int) $input->getOption('ttl-hours'),
            'max_gb' => (float) $input->getOption('max-gb'),
            'dry_run' => (bool) $input->getOption('dry-run'),
            'active_window_seconds' => (int) $input->getOption('active-window-seconds'),
        ]);

        $verb = $result->dryRun ? 'Would delete' : 'Deleted';

        sprintf(
            'Cache sweep (%s, before=%s, after=%s, freed=%s)',
            $result->dryRun ? 'DRY RUN' : 'applied',
            $this->formatBytes($result->totalCacheBytesBefore),
            $this->formatBytes($result->totalCacheBytesAfter),
            $this->formatBytes($result->bytesFreed),
        ) |> TerminalText::literal(...) |> $io->section(...);

        if ($result->deletedCount() > 0) {
            $rows = array_map(
                static fn (string $id) => ['deleted', $id],
                $result->deletedDirectories,
            );
            (new Table($output))->setHeaders(['Action', 'Cache directory'])->setRows(TerminalText::literalRows($rows))->render();
            $io->text(sprintf('<info>%s %d director%s.</info>', $verb, $result->deletedCount(), $result->deletedCount() === 1 ? 'y' : 'ies'));
        } else {
            $io->text('<info>No directories matched the sweep policy.</info>');
        }

        if ($result->deletedDiscMenuSessions > 0) {
            $io->text(TerminalText::literal($result->describeDeletedDiscMenuSessions()));
        }

        if (count($result->skippedActive) > 0) {
            sprintf('<comment>Protected %d active director%s.</comment>', count($result->skippedActive), count($result->skippedActive) === 1 ? 'y' : 'ies') |> $io->text(...);
            $io->listing(array_map(TerminalText::literal(...), $result->skippedActive));
        }

        if ($result->failedDirectories !== []) {
            $errors = $io->getErrorStyle();
            sprintf(
                'Could not measure or remove %d director%s; the log says why, and the next sweep tries again.',
                count($result->failedDirectories),
                count($result->failedDirectories) === 1 ? 'y' : 'ies',
            ) |> $errors->error(...);
            $errors->listing(array_map(TerminalText::literal(...), $result->failedDirectories));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    public static function schedulerParameters(): array
    {
        return [
            'ttl-hours' => [
                'type' => 'int',
                'required' => false,
                'description' => 'Hours of idle age before a cache unit is swept.',
                'default' => SweepTranscodeCacheHandler::DEFAULT_TTL_HOURS,
            ],
            'max-gb' => [
                'type' => 'float',
                'required' => false,
                'description' => 'Cache size budget in GB; the least recently written units beyond it are evicted.',
                'default' => SweepTranscodeCacheHandler::DEFAULT_MAX_GB,
            ],
            'dry-run' => [
                'type' => 'bool',
                'required' => false,
                'description' => 'Report only; do not delete.',
                'default' => false,
            ],
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return sprintf('%.2f GB', $bytes / 1024 / 1024 / 1024);
        }
        if ($bytes >= 1024 * 1024) {
            return sprintf('%.2f MB', $bytes / 1024 / 1024);
        }
        if ($bytes >= 1024) {
            return sprintf('%.2f KB', $bytes / 1024);
        }

        return $bytes . ' B';
    }
}
