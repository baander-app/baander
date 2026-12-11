<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Event;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\BootstrapMemory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:outbox:consume', description: 'Relay durable notification events and delivery intents.')]
final class RelayOutboxWorkerCommand extends Command implements SignalableCommandInterface
{
    private const int BATCH_SIZE = 50;

    private bool $stopping = false;

    public function __construct(
        private readonly OutboxRelayPass $pass,
        private readonly DeploymentProfile $deploymentProfile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Process one bounded batch and exit.');
        $this->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Maximum worker lifetime in seconds.', '3600');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->stopping = false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('time-limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 86400]]);
        if ($limit === false) {
            $output->writeln('<error>Time limit must be between 1 and 86400 seconds.</error>');
            return Command::INVALID;
        }
        $deadline = microtime(true) + $limit;
        if (!$input->getOption('once')) {
            BootstrapMemory::release();
        }
        do {
            $failed = $this->pass->run(self::BATCH_SIZE)->failed;
            if ($input->getOption('once')) {
                return $failed ? Command::FAILURE : Command::SUCCESS;
            }
            if (!$this->stopping && microtime(true) < $deadline) {
                usleep(1_000_000);
            }
        } while (!$this->stopping && microtime(true) < $deadline && memory_get_usage(true) < $this->deploymentProfile->phpHeapMiB() * 1024 * 1024);

        return Command::SUCCESS;
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return [SIGTERM, SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;
        return false;
    }
}
