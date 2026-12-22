<?php

declare(strict_types=1);

namespace App\UserPreference\Application\CommandHandler;

use App\Shared\Application\Exception\UnknownSettingException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Port\UserSettingChangeParticipantInterface;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Command\ResetUserSettingCommand;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ResetUserSettingHandler
{
    /** @param iterable<UserSettingChangeParticipantInterface> $participants */
    public function __construct(
        private UserSettingsReader $settings,
        private UserSettingStoreInterface $store,
        private TransactionPortInterface $transaction,
        #[AutowireIterator(UserSettingChangeParticipantInterface::class)]
        private iterable $participants,
    ) {
    }

    /**
     * @throws UnknownSettingException when no user setting has the key
     */
    #[AsMessageHandler]
    public function __invoke(ResetUserSettingCommand $command): void
    {
        $definition = $this->settings->definition($command->key);
        $userId = Uuid::fromString($command->userId);
        $this->transaction->run(function () use ($userId, $definition): void {
            $this->store->delete($userId, $definition->key);
            foreach ($this->participants as $participant) {
                $participant->userSettingChanged($userId, $definition->key, null);
            }
        });
    }
}
