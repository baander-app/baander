<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\Exception\UserNotFoundException;
use App\Shared\Application\Actor;
use App\Shared\Application\Exception\InvalidSettingValuesException;
use App\Shared\Application\Exception\UnknownSettingException;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use Closure;
use Psr\Log\LoggerInterface;

/**
 * Reads and changes a user's settings on an administrator's behalf. The admin
 * user settings API and `app:user:setting` both go through here, and every
 * change is logged and recorded with who made it and the stored value before and
 * after.
 */
final readonly class AdminUserSettings
{
    /** The actor logged for a change made on the command line, where nobody is signed in. */
    public const string CLI_ACTOR = Actor::CLI;

    public function __construct(
        private UserLookup $users,
        private UserSettingsContractInterface $settings,
        private AdministratorActionsInterface $actions,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $user the user's email address or public ID
     *
     * @return list<UserSettingView>
     *
     * @throws UserNotFoundException when no user has the email address or public ID
     */
    public function settings(string $user): array
    {
        return $this->settings->settings($this->userId($user));
    }

    /**
     * @param string $user the user's email address or public ID
     *
     * @throws UserNotFoundException   when no user has the email address or public ID
     * @throws UnknownSettingException when no user setting has the key
     */
    public function setting(string $user, string $key): UserSettingView
    {
        return $this->settings->setting($this->userId($user), $key);
    }

    /**
     * @param string $actorId the signed-in administrator's id, or {@see self::CLI_ACTOR}
     * @param string $user    the user's email address or public ID
     * @param mixed  $value   a CLI string or a JSON value, parsed against the setting's definition
     *
     * @throws UserNotFoundException         when no user has the email address or public ID
     * @throws UnknownSettingException       when no user setting has the key
     * @throws InvalidSettingValuesException when the value is not allowed
     */
    public function set(string $actorId, string $user, string $key, mixed $value): UserSettingView
    {
        return $this->change('An administrator changed a user setting.', $actorId, $user, $key, fn (string $userId) => $this->settings->set($userId, $key, $value));
    }

    /**
     * @param string $actorId the signed-in administrator's id, or {@see self::CLI_ACTOR}
     * @param string $user    the user's email address or public ID
     *
     * @throws UserNotFoundException   when no user has the email address or public ID
     * @throws UnknownSettingException when no user setting has the key
     */
    public function reset(string $actorId, string $user, string $key): UserSettingView
    {
        return $this->change('An administrator reset a user setting.', $actorId, $user, $key, fn (string $userId) => $this->settings->reset($userId, $key));
    }

    /**
     * @throws UserNotFoundException when no user has the email address or public ID
     */
    private function userId(string $user): string
    {
        return $this->users->byIdentifier($user)->getId()->toString();
    }

    /**
     * @param string                $user  the user's email address or public ID
     * @param Closure(string): void $write takes the user's ID
     */
    private function change(string $message, string $actorId, string $user, string $key, Closure $write): UserSettingView
    {
        $userId = $this->userId($user);
        [$before, $after] = $this->transaction->run(function () use ($actorId, $user, $userId, $key, $write): array {
            $member = Uuid::fromString($userId);
            // Before the setting's row and the member's downloads, which the deletion of their account
            // reaches after it has locked the account.
            if (!$this->actions->holdAccounts($actorId, $member)) {
                throw UserNotFoundException::forIdentifier($user);
            }
            $before = $this->settings->setting($userId, $key);
            $write($userId);
            $after = $this->settings->setting($userId, $key);
            $this->actions->record(AdministratorAction::UserSettingChanged, $actorId, $member, details: [
                'key' => $after->key,
                'oldValue' => $before->storedValue,
                'newValue' => $after->storedValue,
            ]);

            return [$before, $after];
        });
        $this->logger->info($message, [
            'actor_id' => $actorId,
            'target_id' => $userId,
            'key' => $after->key,
            'old_value' => $before->storedValue,
            'new_value' => $after->storedValue,
        ]);

        return $after;
    }
}
