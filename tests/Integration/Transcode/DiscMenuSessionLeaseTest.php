<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use PHPUnit\Framework\TestCase;

/**
 * A worker's claim is a lease fenced by its token. Once another worker holds the session, none of
 * the earlier claim's writes lands; a client that stops reading fails the session at the next
 * renewal, and its worker can then only release the claim. A menu or title whose lease lapsed has
 * no worker left behind it and fails when its player reads it or when the cache sweep finds it,
 * whichever comes first.
 */
final class DiscMenuSessionLeaseTest extends TestCase
{
    use DiscMenuSessionHarness;

    private const int LEASE = 30;
    private const int SILENCE = 60;

    public function testAReclaimedSessionRefusesEveryWriteOfTheEarlierClaim(): void
    {
        [$session] = $this->openSession();
        $first = $this->claim($session, 'first-worker');
        $this->age($session, 'lease_expires_at', 1);
        $second = $this->claim($session, 'second-worker');
        $reclaimed = $this->row($session);

        self::assertFalse($this->store->renew($first, self::LEASE, self::SILENCE));
        self::assertFalse($this->store->publish($first, DiscMenuStatus::Menu, self::menuState(), 0));
        self::assertSame([], $this->store->inputsAfter($first, 0));
        $this->store->finish($first, DiscMenuStatus::Failed, new DiscMenuState(error: 'The earlier worker stopped.'));

        self::assertSame($reclaimed, $this->row($session), 'No write of the earlier claim changed the session.');
        self::assertSame('second-worker', $reclaimed['claim_token']);
        self::assertTrue($this->store->publish($second, DiscMenuStatus::Menu, self::menuState(), 0));
        self::assertSame('menu', $this->row($session)['status']);
    }

    public function testALeaseLapsesByTheDatabaseClock(): void
    {
        [$session] = $this->openSession();
        $first = $this->store->claim($session, 'first-worker', 1) ?? throw new \LogicException('The session could not be claimed.');

        self::assertNull($this->store->claim($session, 'second-worker', self::LEASE));
        self::assertSame([], $this->store->pending(10));
        $this->awaitLapse($session);

        self::assertFalse($this->store->publish($first, DiscMenuStatus::Menu, self::menuState(), 0), 'A lapsed lease no longer admits a publish.');
        self::assertEquals([$session], $this->store->pending(10));
        $second = $this->claim($session, 'second-worker');
        self::assertFalse($this->store->renew($first, self::LEASE, self::SILENCE));
        self::assertTrue($this->store->renew($second, self::LEASE, self::SILENCE));
        self::assertTrue($this->observer->fetchOne(
            'SELECT lease_expires_at > clock_timestamp() + make_interval(secs => :seconds) FROM disc_menu_sessions WHERE id = :id',
            ['seconds' => self::LEASE - 5, 'id' => $session->toString()],
        ));
    }

    public function testAClientSilentWhileTheMenuPreparesFailsTheSessionAndItsWorkerOnlyReleasesTheClaim(): void
    {
        [$session, $owner, $client] = $this->openSession();
        $claim = $this->claim($session, 'first-worker');
        $this->age($session, 'client_read_at', self::SILENCE + 1);

        self::assertFalse($this->store->renew($claim, self::LEASE, self::SILENCE));
        self::assertFalse($this->store->publish($claim, DiscMenuStatus::Menu, self::menuState(), 0));
        $this->store->finish($claim, DiscMenuStatus::Closed, new DiscMenuState(title: new DiscMenuTitle(new PublicId(), 1, 0.0, null, null)));

        $view = $this->store->read($session, $owner, $client);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame(1, $view->revision);
        self::assertNotNull($view->state->error);
        self::assertNull($view->state->title);
        $row = $this->row($session);
        self::assertNull($row['claim_token']);
        self::assertNull($row['lease_expires_at']);
        self::assertSame([], $this->store->pending(10));
        self::assertNull($this->store->claim($session, 'second-worker', self::LEASE));
    }

    public function testOnlyThePlayersReadKeepsAQuietClientAlive(): void
    {
        [$session, $owner, $client] = $this->openSession();
        $claim = $this->claim($session, 'first-worker');

        $this->age($session, 'client_read_at', self::SILENCE + 1);
        self::assertNotNull($this->store->read($session, $owner, $client));
        self::assertTrue($this->store->renew($claim, self::LEASE, self::SILENCE));

        $this->age($session, 'client_read_at', self::SILENCE + 1);
        self::assertNull($this->store->read($session, Uuid::generate(), $client));
        self::assertNull($this->store->read($session, $owner, Uuid::v7()), 'Another player of the owner.');
        self::assertFalse($this->store->renew($claim, self::LEASE, self::SILENCE));
        self::assertSame('failed', $this->row($session)['status']);
    }

    public function testAMenuOrTitleWhoseLeaseLapsedFailsWhenItsPlayerReadsIt(): void
    {
        foreach ([DiscMenuStatus::Menu, DiscMenuStatus::Content] as $status) {
            [$session, $owner, $client] = $this->openSession();
            $claim = $this->claim($session, 'stopped-worker');
            $state = $status === DiscMenuStatus::Menu
                ? self::menuState()
                : new DiscMenuState(title: new DiscMenuTitle(new PublicId(), 1, 61.2, 'en', null, 1, 1, 0, null));
            self::assertTrue($this->store->publish($claim, $status, $state, 0));
            $this->age($session, 'lease_expires_at', 1);

            self::assertFalse($this->store->renew($claim, self::LEASE, self::SILENCE), 'A lapsed lease no longer renews.');
            $this->store->finish($claim, DiscMenuStatus::Closed, new DiscMenuState());
            self::assertSame($status->value, $this->row($session)['status'], 'A lapsed lease no longer finishes the session.');
            self::assertNull($this->store->claim($session, 'second-worker', self::LEASE), 'Only a preparing session is claimed.');
            self::assertSame([], $this->store->pending(10));

            $view = $this->store->read($session, $owner, $client);

            self::assertSame(DiscMenuStatus::Failed, $view?->status, $status->value);
            self::assertSame(2, $view->revision);
            self::assertSame('The disc menu stopped because its media worker stopped. Open it again.', $view->state->error);
            self::assertEquals($state->presentations, $view->state->presentations, 'The failure keeps what the session showed.');
            self::assertEquals($state->title, $view->state->title);
            self::assertSame($view->revision, $this->store->read($session, $owner, $client)?->revision, 'A failed session stays failed.');
        }
    }

    public function testTheSweepPassesOverALapsedMenuAnotherTransactionHoldsAndTheMenuFailsOnce(): void
    {
        [$session, $owner, $client] = $this->openSession();
        $claim = $this->claim($session, 'stopped-worker');
        self::assertTrue($this->store->publish($claim, DiscMenuStatus::Menu, self::menuState(), 0));
        $this->age($session, 'lease_expires_at', 1);
        // Without SKIP LOCKED the sweep would wait on the held row; the timeout turns that wait into a failure.
        $this->writer->executeStatement("SET lock_timeout = '2s'");

        $this->observer->beginTransaction();
        $this->observer->fetchOne('SELECT 1 FROM disc_menu_sessions WHERE id = :id FOR UPDATE', ['id' => $session->toString()]);
        self::assertSame(0, $this->store->failLapsedSessions(100), 'The sweep passes over the held row.');
        // The holder fails the menu as a player's read that found the lease lapsed does.
        $this->observer->executeStatement(
            "UPDATE disc_menu_sessions SET status = 'failed', revision = revision + 1 WHERE id = :id",
            ['id' => $session->toString()],
        );
        $this->observer->commit();

        self::assertSame(0, $this->store->failLapsedSessions(100), 'A failed menu is not lapsed.');
        self::assertSame(2, $this->store->read($session, $owner, $client)?->revision, 'The menu failed once.');
    }

    public function testAWatchReportsALapsedMenuAsFailed(): void
    {
        [$session, $owner, $client] = $this->openSession();
        $claim = $this->claim($session, 'stopped-worker');
        self::assertTrue($this->store->publish($claim, DiscMenuStatus::Menu, self::menuState(), 0));
        $watched = [$session->toString() => ['owner' => $owner, 'client' => $client, 'revision' => 1]];
        self::assertSame([], $this->store->changedSince($watched));
        $this->age($session, 'lease_expires_at', 1);

        $changed = $this->store->changedSince($watched);

        self::assertCount(1, $changed);
        self::assertSame(DiscMenuStatus::Failed, $changed[0]->status);
        self::assertSame(2, $changed[0]->revision);
    }

    public function testAPreparingSessionWhoseLeaseLapsedWaitsForAnotherWorker(): void
    {
        [$session, $owner, $client] = $this->openSession();
        $this->claim($session, 'stopped-worker');
        $this->age($session, 'lease_expires_at', 1);

        self::assertSame(DiscMenuStatus::Preparing, $this->store->read($session, $owner, $client)?->status);
        self::assertEquals([$session], $this->store->pending(10));
    }

    private function claim(Uuid $session, string $token): DiscMenuSessionClaim
    {
        return $this->store->claim($session, $token, self::LEASE) ?? throw new \LogicException('The session could not be claimed.');
    }

    private function awaitLapse(Uuid $session): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        while (hrtime(true) < $deadline) {
            if ($this->observer->fetchOne('SELECT lease_expires_at <= clock_timestamp() FROM disc_menu_sessions WHERE id = :id', ['id' => $session->toString()]) === true) {
                return;
            }
            usleep(50_000);
        }
        self::fail('The one-second lease did not lapse.');
    }

    private static function menuState(): DiscMenuState
    {
        return new DiscMenuState(
            [new DiscMenuPresentation(1, 'loop', '4:3', 720, 480, true)],
            new DiscMenuOverlay(2, 1, 1, []),
        );
    }
}
