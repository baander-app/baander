<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\AdministratorAction\PurgeAdministratorActionsCommand;
use App\Auth\Application\CommandHandler\AdministratorAction\PurgeAdministratorActionsHandler;
use App\Auth\Application\DTO\RecordedAdministratorAction;
use App\Auth\Application\Port\AdministratorActionLogInterface;
use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;

final class AdministratorActionStoreTest extends TestCase
{
    private AdministratorActionsInterface $actions;
    private AdministratorActionLogInterface $log;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $actions = static::getContainer()->get(AdministratorActionsInterface::class);
        $log = static::getContainer()->get(AdministratorActionLogInterface::class);
        self::assertInstanceOf(AdministratorActionsInterface::class, $actions);
        self::assertInstanceOf(AdministratorActionLogInterface::class, $log);
        [$this->actions, $this->log] = [$actions, $log];
        $this->connection = $this->entityManager->getConnection();
        $this->connection->executeStatement('DELETE FROM administrator_actions');
    }

    public function testARecordNamesTheActionTheAccountsTheSubjectAndTheDetails(): void
    {
        $administrator = $this->createSuperAdminUser();
        $member = $this->createTestUser(name: 'Mette');
        $party = new PublicId();
        $before = new \DateTimeImmutable('-1 second');

        $this->record(AdministratorAction::PartyMemberRemoved, $administrator->getId()->toString(), $member->getId(), $party, ['member' => true]);

        [$recorded] = $this->all();
        self::assertSame(AdministratorAction::PartyMemberRemoved, $recorded->action);
        self::assertFalse($recorded->byConsole);
        self::assertTrue($recorded->actor?->publicId->equals($administrator->getPublicId()));
        self::assertSame($administrator->getName(), $recorded->actor->name);
        self::assertTrue($recorded->affectedUser?->publicId->equals($member->getPublicId()));
        self::assertSame('Mette', $recorded->affectedUser->name);
        self::assertTrue($recorded->subject?->equals($party));
        self::assertSame(['member' => true], $recorded->details);
        self::assertGreaterThan($before, $recorded->occurredAt);
        self::assertLessThan(new \DateTimeImmutable('+1 second'), $recorded->occurredAt);
    }

    public function testAnActionOnTheConsoleNamesNoAccount(): void
    {
        $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => ['login'], 'failed' => []]);

        [$recorded] = $this->all();
        self::assertTrue($recorded->byConsole);
        self::assertNull($recorded->actor);
        self::assertNull($recorded->affectedUser);
        self::assertNull($recorded->subject);
        self::assertSame(['failed' => [], 'limiters' => ['login']], self::sorted($recorded->details));
    }

    public function testARecordWithoutDetailsHasNone(): void
    {
        $this->record(AdministratorAction::PartyEnded, Actor::CLI);

        self::assertSame([], $this->all()[0]->details);
    }

    public function testARecordRollsBackWithItsAction(): void
    {
        $this->connection->beginTransaction();
        $this->actions->record(AdministratorAction::PartyEnded, Actor::CLI);
        $this->connection->rollBack();

        self::assertSame([], $this->all());
    }

    public function testARecordOutsideATransactionIsRefused(): void
    {
        self::assertFalse($this->connection->isTransactionActive());

        $this->expectException(\LogicException::class);
        $this->actions->record(AdministratorAction::PartyEnded, Actor::CLI);
    }

    public function testDeletedAccountsLeaveTheRecordAndTheirNamesGo(): void
    {
        $administrator = $this->createSuperAdminUser()->getId();
        $member = $this->createTestUser()->getId();
        $this->record(AdministratorAction::UserSettingChanged, $administrator->toString(), $member, details: ['key' => 'download.allowed', 'oldValue' => null, 'newValue' => false]);

        $this->connection->executeStatement('DELETE FROM users WHERE id IN (?, ?)', [$administrator->toString(), $member->toString()]);

        [$recorded] = $this->all();
        self::assertNull($recorded->actor);
        self::assertNull($recorded->affectedUser);
        self::assertFalse($recorded->byConsole, 'A deleted administrator is not the console.');
        self::assertSame(['key' => 'download.allowed', 'newValue' => false, 'oldValue' => null], self::sorted($recorded->details));
    }

    public function testAnAccountThatIsGoneIsLeftOutOfANewRecord(): void
    {
        $this->record(AdministratorAction::PartyEnded, new Uuid()->toString(), new Uuid());

        [$recorded] = $this->all();
        self::assertNull($recorded->actor);
        self::assertNull($recorded->affectedUser);
        self::assertFalse($recorded->byConsole);
    }

    public function testPagesJoinToTheWholeListNewestFirst(): void
    {
        foreach (['first', 'second', 'third'] as $limiter) {
            $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => [$limiter]]);
        }

        $pages = [];
        foreach (range(0, 3) as $offset) {
            $page = $this->log->page(1, $offset);
            self::assertSame(3, $page->total);
            $pages = [...$pages, ...$page->actions];
        }

        self::assertSame(['third', 'second', 'first'], array_map(static fn (RecordedAdministratorAction $action): mixed => $action->details['limiters'][0] ?? null, $pages));
    }

    public function testARecordPastTheYearIsHiddenAndThenDeletedByTheJob(): void
    {
        $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => ['old']]);
        $this->connection->executeStatement("UPDATE administrator_actions SET occurred_at = now() - INTERVAL '1 year 1 minute'");
        $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => ['kept']]);
        $this->connection->executeStatement("UPDATE administrator_actions SET occurred_at = now() - INTERVAL '1 year' + INTERVAL '1 hour' WHERE occurred_at > now() - INTERVAL '1 day'");

        $page = $this->log->page(10, 0);
        self::assertSame(1, $page->total);
        self::assertSame(['limiters' => ['kept']], $page->actions[0]->details);
        self::assertSame(2, $this->stored());

        self::assertSame('Deleted 1 record of administrator actions that was more than a year old.', $this->purge());
        self::assertSame(1, $this->stored());
        self::assertSame('Deleted 0 records of administrator actions that were more than a year old.', $this->purge());
    }

    /** @param non-empty-string $constraint */
    #[TestWith(['chk_administrator_actions_action', "'account_disabled', false, '{}'"])]
    #[TestWith(['chk_administrator_actions_details_object', "'party_ended', false, '[]'"])]
    public function testTheTableRefusesWhatNoReaderExpects(string $constraint, string $values): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/' . $constraint . '/');
        $this->connection->executeStatement("INSERT INTO administrator_actions (id, occurred_at, action, by_console, details) VALUES (gen_random_uuid(), now(), {$values})");
    }

    public function testTheTableRefusesAnAccountForTheConsole(): void
    {
        $administrator = $this->createSuperAdminUser()->getId()->toString();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/chk_administrator_actions_console_has_no_account/');
        $this->connection->executeStatement("INSERT INTO administrator_actions (id, occurred_at, action, by_console, actor_user_id, details) VALUES (gen_random_uuid(), now(), 'party_ended', true, ?, '{}')", [$administrator]);
    }

    /** @param array<string, mixed> $details */
    private function record(AdministratorAction $action, string $actor, ?Uuid $affected = null, ?PublicId $subject = null, array $details = []): void
    {
        $this->connection->transactional(fn () => $this->actions->record($action, $actor, $affected, $subject, $details));
    }

    /** @return list<RecordedAdministratorAction> */
    private function all(): array
    {
        return $this->log->page(100, 0)->actions;
    }

    private function purge(): string
    {
        return new PurgeAdministratorActionsHandler($this->log)(new PurgeAdministratorActionsCommand());
    }

    private function stored(): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM administrator_actions');
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $details): array
    {
        ksort($details);

        return $details;
    }
}
