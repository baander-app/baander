<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Application\CommandHandler;

use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\UserSettingChangeParticipantInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\UserPreference\Application\Command\ResetUserSettingCommand;
use App\UserPreference\Application\Command\SetUserSettingCommand;
use App\UserPreference\Application\CommandHandler\ResetUserSettingHandler;
use App\UserPreference\Application\CommandHandler\SetUserSettingHandler;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use PHPUnit\Framework\TestCase;

/** Every stored or removed user setting is announced to its participants after the write. */
final class UserSettingChangeParticipantsTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $stored = [];
    /** @var list<array{key: string, value: bool|int|string|null, seen: mixed}> */
    private array $calls = [];

    public function testSetAndResetAnnounceTheStoredValueAfterTheWrite(): void
    {
        $member = Uuid::generate();
        $store = $this->store();
        $participant = $this->participant($store);
        $reader = new UserSettingsReader(
            new SettingDefinitionRegistry([new DownloadSettingDefinitions()]),
            $store,
            $this->createStub(SystemSettingsPortInterface::class),
        );
        $set = new SetUserSettingHandler($reader, new SettingValueParser(), $store, new PassThroughTransaction(), [$participant]);
        $reset = new ResetUserSettingHandler($reader, $store, new PassThroughTransaction(), [$participant]);

        $set(new SetUserSettingCommand($member->toString(), DownloadSettingDefinitions::ALLOWED, false));
        self::assertSame(
            [['key' => DownloadSettingDefinitions::ALLOWED, 'value' => false, 'seen' => false]],
            $this->calls,
            'The participant sees the saved value.',
        );

        $reset(new ResetUserSettingCommand($member->toString(), DownloadSettingDefinitions::ALLOWED));
        self::assertSame(
            [
                ['key' => DownloadSettingDefinitions::ALLOWED, 'value' => false, 'seen' => false],
                ['key' => DownloadSettingDefinitions::ALLOWED, 'value' => null, 'seen' => null],
            ],
            $this->calls,
            'The reset participant sees the removed explicit choice.',
        );
        self::assertSame([], $this->stored);
    }

    private function store(): UserSettingStoreInterface
    {
        $stored = &$this->stored;

        return new class ($stored) implements UserSettingStoreInterface {
            /** @param array<string, array<string, mixed>> $stored */
            public function __construct(private array &$stored)
            {
            }

            public function findAll(Uuid $userId): array
            {
                return $this->stored[$userId->toString()] ?? [];
            }

            public function find(Uuid $userId, string $key): mixed
            {
                return $this->stored[$userId->toString()][$key] ?? null;
            }

            public function save(Uuid $userId, string $key, bool|int|string $value): void
            {
                $this->stored[$userId->toString()][$key] = $value;
            }

            public function delete(Uuid $userId, string $key): void
            {
                unset($this->stored[$userId->toString()][$key]);
                if (($this->stored[$userId->toString()] ?? []) === []) {
                    unset($this->stored[$userId->toString()]);
                }
            }
        };
    }

    private function participant(UserSettingStoreInterface $store): UserSettingChangeParticipantInterface
    {
        $calls = &$this->calls;

        return new class ($calls, $store) implements UserSettingChangeParticipantInterface {
            /** @param list<array{key: string, value: bool|int|string|null, seen: mixed}> $calls */
            public function __construct(private array &$calls, private UserSettingStoreInterface $store)
            {
            }

            public function userSettingChanged(Uuid $userId, string $key, bool|int|string|null $value): void
            {
                $this->calls[] = ['key' => $key, 'value' => $value, 'seen' => $this->store->find($userId, $key)];
            }
        };
    }
}
