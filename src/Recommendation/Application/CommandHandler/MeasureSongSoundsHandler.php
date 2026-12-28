<?php

declare(strict_types=1);

namespace App\Recommendation\Application\CommandHandler;

use App\Recommendation\Application\Command\MeasureSongSoundsCommand;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class MeasureSongSoundsHandler
{
    public function __construct(
        private SystemSettingsPortInterface $settings,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return string what the run did, for the scheduled job's result */
    #[AsMessageHandler]
    public function __invoke(MeasureSongSoundsCommand $command): string
    {
        if ($this->settings->get(RecommendationSettingDefinitions::AUTO_GENERATE) !== true) {
            return GenerateRecommendationsHandler::SKIPPED_AUTO_GENERATE_OFF;
        }
        $this->bus->dispatch(new MeasureSongSoundsMessage(automatic: true));

        return 'measuring requested';
    }
}
