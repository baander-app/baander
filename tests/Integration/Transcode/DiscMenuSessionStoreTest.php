<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Integration\OwnershipPersistenceHarness;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use PHPUnit\Framework\TestCase;

final class DiscMenuSessionStoreTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const int LEASE = 30;
    private const int SILENCE = 60;

    private DiscMenuSessionStore $store;
    private PublicId $video;

    private function store(): DiscMenuSessionStore
    {
        return $this->store ??= new DiscMenuSessionStore($this->manager);
    }

    private function video(): PublicId
    {
        if (!isset($this->video)) {
            $entity = new VideoEntity(new PublicId(), '/media/disc-menu-test/VIDEO_TS', bin2hex(random_bytes(16)));
            $this->manager->persist($entity);
            $this->manager->flush();
            $this->video = $entity->getPublicId();
        }

        return $this->video;
    }

    public function testTheMappingMatchesTheMigratedTable(): void
    {
        $this->assertSchemaComparisonIsClean(['disc_menu_sessions']);
    }

    public function testOpeningASessionClosesTheOwnersOtherOpenSessionsOnly(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $first = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $neighbour = $this->store()->open(Uuid::v7(), $other, $this->video());
        $this->menu($first->id);

        $second = $this->store()->open(Uuid::v7(), $owner, $this->video());

        self::assertSame(DiscMenuStatus::Preparing, $second->status);
        self::assertSame(0, $second->revision);
        self::assertTrue($second->ownerId->equals($owner));
        self::assertTrue($second->videoPublicId->equals($this->video()));
        self::assertEquals(new DiscMenuState(), $second->state);
        self::assertSame(DiscMenuStatus::Closed, $this->store()->read($first->id, $owner)?->status);
        self::assertSame(DiscMenuStatus::Preparing, $this->store()->read($neighbour->id, $other)?->status);
    }

    public function testOpeningASessionForAnUnknownVideoChangesNothing(): void
    {
        $owner = $this->createUser();
        $open = $this->store()->open(Uuid::v7(), $owner, $this->video());

        try {
            $this->store()->open(Uuid::v7(), $owner, new PublicId());
            self::fail('An unknown video opened a session.');
        } catch (NotFoundException) {
        }

        self::assertSame(DiscMenuStatus::Preparing, $this->store()->read($open->id, $owner)?->status);
    }

    public function testOnlyTheOwnerReadsASessionAndAReadIsRecordedAtMostEveryFiveSeconds(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());

        self::assertNull($this->store()->read($session->id, $this->createUser()));
        self::assertNull($this->store()->read(Uuid::v7(), $owner));

        $this->age($session->id, 'client_read_at', 3);
        $recent = $this->column($session->id, 'client_read_at');
        self::assertNotNull($this->store()->read($session->id, $owner));
        self::assertSame($recent, $this->column($session->id, 'client_read_at'));

        $this->age($session->id, 'client_read_at', 10);
        $stale = $this->column($session->id, 'client_read_at');
        self::assertNotNull($this->store()->read($session->id, $owner));
        self::assertNotSame($stale, $this->column($session->id, 'client_read_at'));
        self::assertSame($this->now(), $this->column($session->id, 'client_read_at'));
    }

    public function testInputIsNumberedBoundedAndOnlyAcceptedWhileAMenuShows(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());

        try {
            $this->store()->queueInput($session->id, $owner, 'key down');
            self::fail('A preparing session accepted input.');
        } catch (ConflictException) {
        }
        self::assertNull($this->store()->queueInput($session->id, $this->createUser(), 'key down'));

        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        for ($index = 1; $index <= 40; ++$index) {
            $this->store()->queueInput($session->id, $owner, 'pointer ' . $index . ' 7');
        }

        $inputs = $this->store()->inputsAfter($claim, 0);
        self::assertCount(32, $inputs);
        self::assertEquals(new DiscMenuInput(9, 'pointer 9 7'), $inputs[0]);
        self::assertEquals(new DiscMenuInput(40, 'pointer 40 7'), $inputs[31]);
        self::assertEquals(
            [new DiscMenuInput(39, 'pointer 39 7'), new DiscMenuInput(40, 'pointer 40 7')],
            $this->store()->inputsAfter($claim, 38),
        );
        self::assertSame([], $this->store()->inputsAfter(new DiscMenuSessionClaim($session->id, 'lost', $owner, $this->video()), 0));
        self::assertSame(40, (int) $this->column($session->id, 'last_input_sequence'));

        $this->store()->finish($claim, DiscMenuStatus::Content, new DiscMenuState());
        $this->expectException(ConflictException::class);
        $this->store()->queueInput($session->id, $owner, 'key enter');
    }

    public function testAClaimHoldsTheSessionUntilItsLeaseExpires(): void
    {
        $owner = $this->createUser();
        $older = $this->store()->open(Uuid::v7(), $this->createUser(), $this->video());
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $this->age($older->id, 'created_at', 5);

        self::assertEquals([$older->id, $session->id], $this->store()->pending(10));
        self::assertEquals([$older->id], $this->store()->pending(1));

        $claim = $this->store()->claim($session->id, 'first-worker', self::LEASE);
        self::assertNotNull($claim);
        self::assertSame('first-worker', $claim->token);
        self::assertTrue($claim->ownerId->equals($owner));
        self::assertTrue($claim->videoPublicId->equals($this->video()));
        self::assertNull($this->store()->claim($session->id, 'second-worker', self::LEASE));
        self::assertEquals([$older->id], $this->store()->pending(10));
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $this->expire($session->id);
        self::assertEquals([$older->id, $session->id], $this->store()->pending(10));
        $next = $this->store()->claim($session->id, 'second-worker', self::LEASE);
        self::assertNotNull($next);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
        self::assertFalse($this->store()->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        self::assertTrue($this->store()->renew($next, self::LEASE, self::SILENCE));
    }

    public function testAReclaimedMenuStartsOverWithoutReplayingEarlierInput(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));
        $this->store()->queueInput($session->id, $owner, 'key down');
        $this->store()->queueInput($session->id, $owner, 'key enter');
        $this->expire($session->id);

        self::assertSame([], $this->store()->pending(10), 'A menu whose worker stopped is not waiting for a first runtime.');
        $next = $this->store()->claim($session->id, 'second-worker', self::LEASE);

        self::assertNotNull($next);
        self::assertSame([], $this->store()->inputsAfter($next, 0));
        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Preparing, $view?->status);
        self::assertEquals(new DiscMenuState(), $view->state);
        self::assertSame(2, $view->revision);

        self::assertTrue($this->store()->publish($next, DiscMenuStatus::Menu, $this->menuState(), 2));
        $this->store()->queueInput($session->id, $owner, 'key up');
        self::assertEquals([new DiscMenuInput(3, 'key up')], $this->store()->inputsAfter($next, 2));
    }

    public function testASilentClientFailsTheSessionOnRenewal(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));

        $this->age($session->id, 'client_read_at', self::SILENCE - 1);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE));
        $this->age($session->id, 'client_read_at', self::SILENCE + 1);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertNotNull($view->state->error);
        self::assertEquals($this->menuState()->presentations, $view->state->presentations);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testPublishingIsFencedByTheClaimAndAdvancesTheRevision(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);
        $state = $this->menuState();

        self::assertFalse($this->store()->publish(new DiscMenuSessionClaim($session->id, 'forged', $owner, $this->video()), DiscMenuStatus::Menu, $state, 0));
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 0));
        $this->store()->queueInput($session->id, $owner, 'key down');
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 1));

        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Menu, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertEquals($state, $view->state);
        self::assertSame(1, (int) $this->column($session->id, 'forwarded_input_sequence'));

        $this->store()->close($session->id, $owner);
        self::assertFalse($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 1));
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testAPublishedTitleEndsTheMenuUntilTheWorkerFinishes(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);
        $title = new DiscMenuState(title: new DiscMenuTitle($this->video(), 3, 412.0, null, 'en'));

        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, $title, 0));
        self::assertFalse($this->store()->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        $this->store()->finish($claim, DiscMenuStatus::Closed, new DiscMenuState());

        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Content, $view?->status);
        self::assertEquals($title, $view->state);
        self::assertNull($this->column($session->id, 'claim_token'));
    }

    public function testFinishingStoresTheFinalStateAndReleasesTheClaim(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);
        $title = new DiscMenuState(title: new DiscMenuTitle($this->video(), 17, 2950.5, 'en', null));

        $this->store()->finish($claim, DiscMenuStatus::Content, $title);

        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Content, $view?->status);
        self::assertEquals($title, $view->state);
        self::assertSame(1, $view->revision);
        self::assertNull($this->column($session->id, 'claim_token'));
        self::assertNull($this->column($session->id, 'lease_expires_at'));
        self::assertNull($this->store()->claim($session->id, 'second-worker', self::LEASE));
    }

    public function testFinishingAfterTheOwnerClosedKeepsTheCloseAndReleasesTheClaim(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());
        $claim = $this->claim($session->id);

        $this->store()->close($session->id, $owner);
        $this->store()->close($session->id, $owner);
        $this->store()->close(Uuid::v7(), $owner);
        $this->store()->finish($claim, DiscMenuStatus::Failed, new DiscMenuState(error: 'runtime stopped'));

        $view = $this->store()->read($session->id, $owner);
        self::assertSame(DiscMenuStatus::Closed, $view?->status);
        self::assertNull($view->state->error);
        self::assertNull($this->column($session->id, 'claim_token'));
    }

    public function testClosingIsLimitedToTheOwner(): void
    {
        $owner = $this->createUser();
        $session = $this->store()->open(Uuid::v7(), $owner, $this->video());

        $this->store()->close($session->id, $this->createUser());

        self::assertSame(DiscMenuStatus::Preparing, $this->store()->read($session->id, $owner)?->status);
    }

    private function claim(Uuid $sessionId): DiscMenuSessionClaim
    {
        return $this->store()->claim($sessionId, 'first-worker', self::LEASE) ?? throw new \LogicException('The session could not be claimed.');
    }

    private function menu(Uuid $sessionId): void
    {
        self::assertTrue($this->store()->publish($this->claim($sessionId), DiscMenuStatus::Menu, $this->menuState(), 0));
    }

    private function menuState(): DiscMenuState
    {
        return new DiscMenuState(
            [new DiscMenuPresentation(1, 'loop', '4:3', 720, 480, true)],
            new DiscMenuOverlay(2, 1, 1, []),
        );
    }

    private function age(Uuid $sessionId, string $column, int $seconds): void
    {
        $this->manager->getConnection()->executeStatement(
            sprintf('UPDATE disc_menu_sessions SET %s = CURRENT_TIMESTAMP - make_interval(secs => :seconds) WHERE id = :id', $column),
            ['seconds' => $seconds, 'id' => $sessionId->toString()],
        );
    }

    private function expire(Uuid $sessionId): void
    {
        $this->age($sessionId, 'lease_expires_at', 1);
    }

    private function column(Uuid $sessionId, string $column): mixed
    {
        return $this->manager->getConnection()->fetchOne(
            sprintf('SELECT %s FROM disc_menu_sessions WHERE id = :id', $column),
            ['id' => $sessionId->toString()],
        );
    }

    private function now(): string
    {
        return (string) $this->manager->getConnection()->fetchOne('SELECT CURRENT_TIMESTAMP');
    }
}
