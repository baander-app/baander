<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RecognizePagesCommand;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\Service\LanguageRound;
use App\Reading\Application\Settings\ReadingSettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class RecognizePagesHandler
{
    public function __construct(
        private SystemSettingsPortInterface $settings,
        private MessageBusInterface $bus,
        private LanguageRound $languages,
    ) {
    }

    /** @return string what the run did, for the scheduled job's result */
    #[AsMessageHandler]
    public function __invoke(RecognizePagesCommand $command): string
    {
        // Most magazines bring their words along, so their languages do not depend on the recognition.
        $this->languages->start();
        if ($this->settings->get(ReadingSettingDefinitions::RECOGNIZE_TEXT) !== true) {
            return 'skipped: ' . ReadingSettingDefinitions::RECOGNIZE_TEXT . ' is off';
        }
        $this->bus->dispatch(new RecognizePagesMessage(automatic: true));

        return 'recognition requested';
    }
}
