<?php

declare(strict_types=1);

namespace App\UserPreference\Application\CommandHandler;

use App\Shared\Application\Exception\InvalidSettingValuesException;
use App\Shared\Application\Exception\UnknownSettingException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Port\UserSettingChangeParticipantInterface;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\Setting\SettingViolation;
use App\Shared\Domain\ValueObject\SubtitleLanguage;
use App\UserPreference\Application\Settings\VideoSettingDefinitions;
use App\UserPreference\Application\Command\SetUserSettingCommand;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetUserSettingHandler
{
    /** @param iterable<UserSettingChangeParticipantInterface> $participants */
    public function __construct(
        private UserSettingsReader $settings,
        private SettingValueParser $parser,
        private UserSettingStoreInterface $store,
        private TransactionPortInterface $transaction,
        #[AutowireIterator(UserSettingChangeParticipantInterface::class)]
        private iterable $participants,
    ) {
    }

    /**
     * @throws UnknownSettingException       when no user setting has the key
     * @throws InvalidSettingValuesException when the value is not allowed
     */
    #[AsMessageHandler]
    public function __invoke(SetUserSettingCommand $command): void
    {
        $definition = $this->settings->definition($command->key);
        $result = $this->parser->parse($definition, $command->value);
        if ($result->violation !== null) {
            throw new InvalidSettingValuesException([$result->violation]);
        }

        $value = $result->typedValue();
        if ($definition->key === VideoSettingDefinitions::SUBTITLE_LANGUAGE) {
            if (!is_string($value) || strlen($value) > 63
                || (!in_array($value, ['source', 'off'], true) && preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/D', $value) !== 1)) {
                throw new InvalidSettingValuesException([new SettingViolation($definition->key, 'Use a language tag, source, or off.')]);
            }
            $value = in_array($value, ['source', 'off'], true) ? $value : SubtitleLanguage::normalize($value);
        }
        $userId = Uuid::fromString($command->userId);
        $this->transaction->run(function () use ($userId, $definition, $value): void {
            $this->store->save($userId, $definition->key, $value);
            foreach ($this->participants as $participant) {
                $participant->userSettingChanged($userId, $definition->key, $value);
            }
        });
    }
}
