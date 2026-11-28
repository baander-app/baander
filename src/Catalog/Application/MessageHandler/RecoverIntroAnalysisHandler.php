<?php

declare(strict_types=1);

namespace App\Catalog\Application\MessageHandler;

use App\Catalog\Application\Command\RecoverIntroAnalysisCommand;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RecoverIntroAnalysisHandler
{
    public function __construct(private IntroAnalysisRunStoreInterface $runs, private MessageBusInterface $bus, private ?DrainOutroAnalysisHandler $outros = null)
    {
    }
    public function __invoke(RecoverIntroAnalysisCommand $message): void
    {
        if ($this->runs->pending() || ($this->outros?->pending() ?? false)) {
            $this->bus->dispatch(new DrainIntroAnalysisMessage());
        }
    }
}
