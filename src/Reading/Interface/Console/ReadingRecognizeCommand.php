<?php

declare(strict_types=1);

namespace App\Reading\Interface\Console;

use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\MessageHandler\RecognizePagesTurnHandler;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Application\Settings\ReadingSettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Queues a round instead of running it: a round takes seconds for each page, hours for a large library, and
 * gives way to other work only between the turns that the workers take.
 */
#[AsCommand(
    name: 'app:reading:recognize',
    description: 'Have the workers recognize the words of magazine pages without text, and show how many issues wait.',
)]
final class ReadingRecognizeCommand extends Command
{
    public function __construct(
        private readonly PageRecognitionStoreInterface $store,
        private readonly WorkRounds $rounds,
        private readonly SystemSettingsPortInterface $settings,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('status', null, InputOption::VALUE_NONE, 'Only show how many issues wait, and start nothing');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $progress = $this->store->progress();
            $isRunning = $this->rounds->isRunning(RecognizePagesTurnHandler::WORK);
            $starts = $input->getOption('status') !== true && !$isRunning && $progress['waitingIssues'] > 0;
            if ($starts) {
                $this->bus->dispatch(new RecognizePagesMessage(automatic: false));
            }
            $status = [
                'started' => $starts,
                'running' => $isRunning,
                'automatic' => $this->settings->get(ReadingSettingDefinitions::RECOGNIZE_TEXT) === true,
                ...$progress,
            ];
            if (AdminCommandSupport::wantsJson($input)) {
                return AdminCommandSupport::json($io, $status);
            }
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        $io->text(match (true) {
            $starts => 'The workers begin with the newest issue.',
            $isRunning => 'The workers are recognizing pages.',
            $progress['waitingIssues'] > 0 => 'Issues wait, and no worker is recognizing pages.',
            default => 'No issue waits.',
        });
        if (!$status['automatic']) {
            $io->text(ReadingSettingDefinitions::RECOGNIZE_TEXT . ' is off: only a round that this command starts recognizes pages.');
        }
        $io->definitionList(
            ['Issues that wait' => $progress['waitingIssues']],
            ['Issues tried again within a day' => $progress['putOffIssues']],
            ['Pages with recognized words' => $progress['recognizedPages']],
        );

        return Command::SUCCESS;
    }
}
