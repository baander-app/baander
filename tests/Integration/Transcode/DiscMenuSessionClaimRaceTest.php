<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Library\LibraryScanClaimRace;
use App\Tests\Fixtures\Transcode\DiscMenuSessionRace;
use PHPUnit\Framework\TestCase;

/**
 * Two workers claim the same session over separate PostgreSQL sessions. The claim is one guarded
 * update: the second waits on the first's row lock and, once that commits, rechecks the guard
 * against the new row and claims nothing.
 */
final class DiscMenuSessionClaimRaceTest extends TestCase
{
    use DiscMenuSessionHarness;

    private const int LEASE = 30;

    public function testOfTwoClaimsOfAPendingSessionTheWaitingOneGetsNothing(): void
    {
        [$session] = $this->openSession();

        $this->claimWhileAContenderWaits($session, 'first-worker', 'second-worker');

        self::assertSame('first-worker', $this->row($session)['claim_token']);
        self::assertSame('preparing', $this->row($session)['status']);
    }

    public function testOfTwoReclaimsOfALapsedLeaseTheWaitingOneGetsNothing(): void
    {
        [$session] = $this->openSession();
        self::assertNotNull($this->store->claim($session, 'stopped-worker', self::LEASE));
        $this->age($session, 'lease_expires_at', 1);

        $this->claimWhileAContenderWaits($session, 'first-worker', 'second-worker');

        self::assertSame('first-worker', $this->row($session)['claim_token']);
        self::assertTrue($this->observer->fetchOne('SELECT lease_expires_at > clock_timestamp() FROM disc_menu_sessions WHERE id = :id', ['id' => $session->toString()]));
    }

    public function testOfFourSimultaneousClaimsExactlyOneSucceeds(): void
    {
        [$session] = $this->openSession();
        $tokens = ['worker-a', 'worker-b', 'worker-c', 'worker-d'];

        $children = array_map(fn (string $token): array => DiscMenuSessionRace::start($this->schema, $session->toString(), $token), $tokens);
        $results = array_map(fn (array $child): array => LibraryScanClaimRace::finish($child, $this->observer), $children);

        $winners = array_values(array_filter($results, static fn (array $result): bool => $result['claimed'] === true));
        self::assertCount(1, $winners);
        self::assertContains($winners[0]['token'], $tokens);
        self::assertSame($winners[0]['token'], $this->row($session)['claim_token']);
    }

    /** The first worker claims inside a transaction; the contender's claim waits on that row lock. */
    private function claimWhileAContenderWaits(Uuid $session, string $first, string $contender): void
    {
        $this->writer->beginTransaction();
        $claim = $this->store->claim($session, $first, self::LEASE);
        self::assertSame($first, $claim?->token);
        $child = DiscMenuSessionRace::start($this->schema, $session->toString(), $contender);
        try {
            LibraryScanClaimRace::awaitLockWait($this->observer, $child);
        } finally {
            $this->writer->commit();
        }

        self::assertSame(['claimed' => false, 'token' => null], LibraryScanClaimRace::finish($child, $this->observer));
    }
}
