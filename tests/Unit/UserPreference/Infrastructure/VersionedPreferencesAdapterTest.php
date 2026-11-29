<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Infrastructure;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Exception\PreferenceVersionConflict;
use App\UserPreference\Application\Port\VersionedPreferenceStoreInterface;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use App\UserPreference\Application\Settings\VersionedPreference;
use App\UserPreference\Domain\Model\PreferenceHistory;
use App\UserPreference\Domain\Model\PreferenceHistoryState;
use App\UserPreference\Domain\Repository\PreferenceHistoryRepositoryInterface;
use App\UserPreference\Infrastructure\VersionedPreferencesAdapter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionedPreferencesAdapterTest extends TestCase
{
    /** @return iterable<string, array{VersionedPreference}> */
    public static function preferences(): iterable
    {
        foreach (VersionedPreference::cases() as $preference) {
            yield $preference->value => [$preference];
        }
    }

    #[DataProvider('preferences')]
    public function testAbsentPreferencesReturnNull(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->exactly(3))->method('findVersioned')->with($userId, $preference)->willReturn(null);
        $adapter = $this->adapter($preference, $store);

        self::assertNull($adapter->getSnapshotForUser($userId));
        self::assertNull($adapter->getForUser($userId));
        self::assertNull($adapter->getVersion($userId));
    }

    #[DataProvider('preferences')]
    public function testSnapshotReadsPayloadAndVersionTogether(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $snapshot = ['payload' => ['value' => 'saved'], 'version' => 7];
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->once())->method('findVersioned')->with($userId, $preference)->willReturn($snapshot);

        self::assertSame($snapshot, $this->adapter($preference, $store)->getSnapshotForUser($userId));
    }

    #[DataProvider('preferences')]
    public function testReadsPayloadAndCurrentVersion(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $payload = ['value' => 'saved'];
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->exactly(2))->method('findVersioned')->with($userId, $preference)
            ->willReturn(['payload' => $payload, 'version' => 7]);
        $adapter = $this->adapter($preference, $store);

        self::assertSame($payload, $adapter->getForUser($userId));
        self::assertSame(7, $adapter->getVersion($userId));
    }

    #[DataProvider('preferences')]
    public function testSaveDelegatesExpectedVersionToAtomicStore(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $payload = ['value' => 'saved'];
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->once())->method('saveVersioned')->with($userId, $preference, $payload, 2)->willReturn(3);
        $history = $this->createMock(PreferenceHistoryRepositoryInterface::class);
        $history->expects($this->never())->method('save');

        self::assertSame(3, $this->adapter($preference, $store, $history)->saveForUser($userId, $payload, 2));
    }

    #[DataProvider('preferences')]
    public function testSavePropagatesVersionConflict(VersionedPreference $preference): void
    {
        $store = $this->createStub(VersionedPreferenceStoreInterface::class);
        $store->method('saveVersioned')->willThrowException(new PreferenceVersionConflict(5));
        $this->expectException(PreferenceVersionConflict::class);

        $this->adapter($preference, $store)->saveForUser(Uuid::generate(), [], 1);
    }

    #[DataProvider('preferences')]
    public function testSaveRequiresRegisteredDocumentDefinition(VersionedPreference $preference): void
    {
        $provider = $this->createStub(SettingDefinitionProviderInterface::class);
        $provider->method('definitions')->willReturn([
            new SettingDefinition(
                key: $preference->key(),
                type: SettingValueType::String,
                scope: SettingScope::User,
                label: 'Unexpected scalar',
                description: 'A scalar registered for a document key.',
                group: 'Preferences',
                default: '',
            ),
        ]);
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->never())->method('saveVersioned');
        $adapter = new VersionedPreferencesAdapter(
            preference: $preference,
            store: $store,
            historyRepository: $this->createStub(PreferenceHistoryRepositoryInterface::class),
            definitions: new SettingDefinitionRegistry([$provider]),
        );
        $this->expectException(\InvalidArgumentException::class);

        $adapter->saveForUser(Uuid::generate(), [], 0);
    }

    #[DataProvider('preferences')]
    public function testHistoryPreservesOrderAndFormatsTimestamps(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $createdAt = new DateTimeImmutable('2026-11-29T12:30:00+01:00');
        $entries = [
            $this->historyEntry($userId, $preference, 2, ['value' => 'new'], $createdAt),
            $this->historyEntry($userId, $preference, 1, ['value' => 'old'], $createdAt),
        ];
        $history = $this->createMock(PreferenceHistoryRepositoryInterface::class);
        $history->expects($this->once())->method('findByUserAndType')->with($userId, $preference->value, 20)
            ->willReturn($entries);
        $adapter = $this->adapter($preference, $this->createStub(VersionedPreferenceStoreInterface::class), $history);

        self::assertSame([
            ['version' => 2, 'payload' => ['value' => 'new'], 'created_at' => '2026-11-29T12:30:00+01:00'],
            ['version' => 1, 'payload' => ['value' => 'old'], 'created_at' => '2026-11-29T12:30:00+01:00'],
        ], $adapter->getHistory($userId));
    }

    #[DataProvider('preferences')]
    public function testHistoryForwardsExplicitLimit(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $history = $this->createMock(PreferenceHistoryRepositoryInterface::class);
        $history->expects($this->once())->method('findByUserAndType')
            ->with($userId, $preference->value, 3)->willReturn([]);
        $adapter = $this->adapter($preference, $this->createStub(VersionedPreferenceStoreInterface::class), $history);

        self::assertSame([], $adapter->getHistory($userId, 3));
    }

    #[DataProvider('preferences')]
    public function testRollbackRestoresHistoryAsNewRevision(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $payload = ['value' => 'old'];
        $history = $this->createMock(PreferenceHistoryRepositoryInterface::class);
        $history->expects($this->once())->method('findByUserAndTypeAndVersion')->with($userId, $preference->value, 2)
            ->willReturn($this->historyEntry($userId, $preference, 2, $payload));
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->once())->method('findVersioned')->with($userId, $preference)
            ->willReturn(['payload' => ['value' => 'current'], 'version' => 4]);
        $store->expects($this->once())->method('saveVersioned')->with($userId, $preference, $payload, 4)->willReturn(5);

        self::assertSame(
            ['payload' => $payload, 'version' => 5],
            $this->adapter($preference, $store, $history)->rollbackTo($userId, 2),
        );
    }

    #[DataProvider('preferences')]
    public function testRollbackUsesAbsentVersionWhenCurrentStateIsMissing(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $payload = ['value' => 'old'];
        $history = $this->createStub(PreferenceHistoryRepositoryInterface::class);
        $history->method('findByUserAndTypeAndVersion')
            ->willReturn($this->historyEntry($userId, $preference, 1, $payload));
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->once())->method('findVersioned')->with($userId, $preference)->willReturn(null);
        $store->expects($this->once())->method('saveVersioned')->with($userId, $preference, $payload, 0)->willReturn(1);

        self::assertSame(
            ['payload' => $payload, 'version' => 1],
            $this->adapter($preference, $store, $history)->rollbackTo($userId, 1),
        );
    }

    #[DataProvider('preferences')]
    public function testMissingRollbackTargetFailsBeforeCurrentStateRead(VersionedPreference $preference): void
    {
        $userId = Uuid::generate();
        $history = $this->createMock(PreferenceHistoryRepositoryInterface::class);
        $history->expects($this->once())->method('findByUserAndTypeAndVersion')
            ->with($userId, $preference->value, 99)->willReturn(null);
        $store = $this->createMock(VersionedPreferenceStoreInterface::class);
        $store->expects($this->never())->method('findVersioned');
        $store->expects($this->never())->method('saveVersioned');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No history entry found for version 99.');

        $this->adapter($preference, $store, $history)->rollbackTo($userId, 99);
    }

    private function adapter(
        VersionedPreference $preference,
        VersionedPreferenceStoreInterface $store,
        ?PreferenceHistoryRepositoryInterface $history = null,
    ): VersionedPreferencesAdapter {
        return new VersionedPreferencesAdapter(
            preference: $preference,
            store: $store,
            historyRepository: $history ?? $this->createStub(PreferenceHistoryRepositoryInterface::class),
            definitions: new SettingDefinitionRegistry([new AccountPreferenceDefinitions()]),
        );
    }

    /** @param array<string, mixed> $payload */
    private function historyEntry(
        Uuid $userId,
        VersionedPreference $preference,
        int $version,
        array $payload,
        ?DateTimeImmutable $createdAt = null,
    ): PreferenceHistory {
        return PreferenceHistory::reconstitute(new PreferenceHistoryState(
            id: Uuid::generate(),
            userId: $userId,
            preferenceType: $preference->value,
            version: $version,
            payload: $payload,
            createdAt: $createdAt ?? new DateTimeImmutable(),
        ));
    }
}
