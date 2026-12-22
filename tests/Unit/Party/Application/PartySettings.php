<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application;

use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Application\Service\SystemSettings;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\CommandHandler\ResetUserSettingHandler;
use App\UserPreference\Application\CommandHandler\SetUserSettingHandler;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use App\UserPreference\Infrastructure\UserSettingsContract;

/**
 * The party settings as the application reads them, over the production definitions and readers
 * with in-memory stores: a value nobody stored is the definition's default.
 */
final class PartySettings
{
    /** @var array<string, mixed> stored system values, by key */
    private array $system = [];
    /** @var array<string, array<string, mixed>> stored user values, by user ID and key */
    private array $users = [];
    /** @var array<string, true> the guest accounts, by user ID */
    private array $guests = [];
    private readonly SystemSettings $systemSettings;
    private readonly UserSettingsContract $userSettings;

    public function __construct()
    {
        $definitions = new SettingDefinitionRegistry([new PartySettingDefinitions()]);
        $this->systemSettings = new SystemSettings($definitions, $this->systemStore());
        $userStore = $this->userStore();
        $reader = new UserSettingsReader($definitions, $userStore, $this->systemSettings);
        $this->userSettings = new UserSettingsContract(
            $reader,
            new SetUserSettingHandler($reader, new SettingValueParser(), $userStore, new PassThroughTransaction(), []),
            new ResetUserSettingHandler($reader, $userStore, new PassThroughTransaction(), []),
        );
    }

    /** Stores a server-wide value, as a super admin's change does. */
    public function setSystem(string $key, bool|int $value): void
    {
        $this->system[$key] = $value;
    }

    /** Stores the user's value, as a super admin's change on their behalf does. */
    public function setForUser(Uuid $userId, string $key, bool $value): void
    {
        $this->userSettings->set($userId->toString(), $key, $value);
    }

    /** Makes the account a guest account, as a super admin's creation does. */
    public function markGuest(Uuid $userId): void
    {
        $this->guests[$userId->toString()] = true;
    }

    public function systemSettings(): SystemSettings
    {
        return $this->systemSettings;
    }

    public function userSettings(): UserSettingsContract
    {
        return $this->userSettings;
    }

    public function limits(): PartyLimits
    {
        return new PartyLimits($this->systemSettings);
    }

    public function hosting(): HostingEligibility
    {
        return new HostingEligibility($this->userSettings, $this->guestAccounts());
    }

    private function guestAccounts(): GuestAccountsInterface
    {
        $guests = &$this->guests;

        return new class ($guests) implements GuestAccountsInterface {
            /** @param array<string, true> $guests */
            public function __construct(private array &$guests)
            {
            }

            public function isGuest(Uuid $userId): bool
            {
                return isset($this->guests[$userId->toString()]);
            }
        };
    }

    private function systemStore(): SystemSettingStoreInterface
    {
        $rows = &$this->system;

        return new class ($rows) implements SystemSettingStoreInterface {
            /** @param array<string, mixed> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function all(): array
            {
                return $this->rows;
            }

            public function find(string $key): mixed
            {
                return $this->rows[$key] ?? null;
            }

            public function save(array $values): void
            {
                $this->rows = [...$this->rows, ...$values];
            }

            public function delete(string $key): void
            {
                unset($this->rows[$key]);
            }
        };
    }

    private function userStore(): UserSettingStoreInterface
    {
        $rows = &$this->users;

        return new class ($rows) implements UserSettingStoreInterface {
            /** @param array<string, array<string, mixed>> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function findAll(Uuid $userId): array
            {
                return $this->rows[$userId->toString()] ?? [];
            }

            public function find(Uuid $userId, string $key): mixed
            {
                return $this->rows[$userId->toString()][$key] ?? null;
            }

            public function save(Uuid $userId, string $key, bool|int|string $value): void
            {
                $this->rows[$userId->toString()][$key] = $value;
            }

            public function delete(Uuid $userId, string $key): void
            {
                unset($this->rows[$userId->toString()][$key]);
            }
        };
    }
}
