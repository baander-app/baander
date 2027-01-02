<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Backend;

use Baander\DevCi\Backend\LockOrders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LockOrdersTest extends TestCase
{
    private const string DELETION = LockOrders::ACCOUNT_DELETION[1];
    private const string MOVE = 'App\WatchedMarkMove::move';

    /** What the deletion of an account reaches by cascades, and what belongs to an album. */
    private const array OWNED = ['users' => ['party_participants', 'resume_positions', 'watched_marks'], 'albums' => ['plays', 'songs']];

    public function testTheMoveOfAWatchedMarkCanDeadlockWithTheDeletionOfItsAccount(): void
    {
        $move = self::order(self::MOVE, ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE', 'tv_episodes' => 'FOR KEY SHARE']);

        self::assertSame(
            [<<<'TEXT'
                Two transactions can deadlock:
                  App\WatchedMarkMove::move
                    holds watched_marks FOR UPDATE: statement 1
                    wants users FOR KEY SHARE: statement 2
                  App\Auth\Application\Service\AccountDeletion::finish
                    holds users FOR UPDATE: statement 1
                    wants watched_marks FOR UPDATE: statement 2
                  Table pairs of these two: [["watched_marks","users"]]
                TEXT],
            LockOrders::problems(self::conflicts([$move, self::deletion()]), []),
        );
        self::assertSame([], self::conflicts([self::order(self::MOVE, ['users' => 'FOR KEY SHARE'], ['watched_marks' => 'FOR UPDATE']), self::deletion()]));
    }

    public function testARunWithoutAnAccountDeletionIsRecognised(): void
    {
        [$first, $later] = LockOrders::ACCOUNT_DELETION;
        self::assertSame([], LockOrders::unrecordedDeletions([self::report([self::order($first, ['users' => 'FOR UPDATE'])]), self::report([self::deletion()])]));
        self::assertSame([$first], LockOrders::unrecordedDeletions([self::report([]), self::report([self::deletion()])]));
        self::assertSame([$first, $later], LockOrders::unrecordedDeletions([self::report([self::order(self::MOVE, ['users' => 'FOR UPDATE'])])]));
        self::assertSame([$first, $later], LockOrders::unrecordedDeletions([]));
    }

    public function testTheFirstTransactionOfADeletionFailsARunToo(): void
    {
        $join = self::order('App\Party::join', ['party_participants' => 'FOR UPDATE'], ['party_sessions' => 'FOR UPDATE']);
        $begin = self::order(LockOrders::ACCOUNT_DELETION[0], ['party_sessions' => 'FOR UPDATE'], ['party_participants' => 'FOR UPDATE']);

        self::assertCount(1, LockOrders::problems(self::conflicts([$join, $begin]), []));
        self::assertSame(['conflicts' => 0, 'tables' => []], LockOrders::others(self::conflicts([$join, $begin])));
    }

    public function testOnlyConflictsWithAnAccountDeletionFailTheRun(): void
    {
        $conflicts = self::conflicts([
            self::order('App\A::run', ['plays' => 'FOR UPDATE'], ['albums' => 'FOR UPDATE'], ['songs' => 'FOR UPDATE']),
            self::order('App\B::run', ['songs' => 'FOR UPDATE'], ['albums' => 'FOR UPDATE'], ['plays' => 'FOR UPDATE']),
            self::order('App\C::run', ['albums' => 'FOR UPDATE'], ['plays' => 'FOR UPDATE']),
            self::order(self::MOVE, ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE']),
            self::deletion(),
        ]);

        self::assertCount(1, LockOrders::problems($conflicts, []));
        self::assertSame(['conflicts' => 3, 'tables' => ['albums / plays' => 2, 'albums / songs' => 1]], LockOrders::others($conflicts));
    }

    public function testAnAcceptedOrderPassesAndAThirdTransactionWithItFails(): void
    {
        $orders = [
            self::order(self::MOVE, ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE']),
            self::deletion(),
        ];
        $accepted = [['openers' => [self::MOVE, self::DELETION], 'tables' => [['watched_marks', 'users']], 'reason' => 'The deletion tries again.']];

        self::assertCount(1, LockOrders::problems(self::conflicts($orders), []));
        self::assertSame([], LockOrders::problems(self::conflicts($orders), $accepted));

        $third = self::order('App\Third::run', ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE']);
        $problems = LockOrders::problems(self::conflicts([...$orders, $third]), $accepted);
        self::assertCount(1, $problems);
        self::assertStringContainsString('App\Third::run', $problems[0]);
    }

    public function testAnotherTablePairOfAcceptedTransactionsFails(): void
    {
        $conflicts = self::conflicts([
            self::order(self::MOVE, ['resume_positions' => 'FOR UPDATE'], ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE']),
            self::deletion(),
        ]);
        $entry = ['openers' => [self::MOVE, self::DELETION], 'tables' => [['watched_marks', 'users'], ['resume_positions', 'watched_marks']], 'reason' => 'The deletion tries again.'];

        $problems = LockOrders::problems($conflicts, [$entry]);
        self::assertCount(1, $problems);
        self::assertStringEndsWith('Table pairs of these two: [["resume_positions","users"]]', $problems[0]);

        $other = [...$entry, 'tables' => [['users', 'resume_positions']]];
        self::assertCount(1, LockOrders::problems($conflicts, [$entry, $other]), 'A pair names the order of the first transaction.');

        $missing = [...$entry, 'tables' => [['resume_positions', 'users']]];
        self::assertSame([], LockOrders::problems($conflicts, [$entry, $missing]));
    }

    public function testTwoDeletionsAreAcceptedInEitherOrderOfTheirTables(): void
    {
        $conflicts = self::conflicts([
            self::order(self::DELETION, ['jobs' => 'FOR UPDATE'], ['images' => 'FOR UPDATE']),
            self::order(self::DELETION, ['images' => 'FOR UPDATE'], ['jobs' => 'FOR UPDATE']),
        ]);

        self::assertCount(1, LockOrders::problems($conflicts, []));
        foreach ([['images', 'jobs'], ['jobs', 'images']] as $tables) {
            self::assertSame([], LockOrders::problems($conflicts, [['openers' => [self::DELETION, self::DELETION], 'tables' => [$tables], 'reason' => 'The other tries again.']]));
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function modes(): iterable
    {
        yield 'a foreign key check passes an update' => ['FOR KEY SHARE', 'FOR NO KEY UPDATE', false];
        yield 'two shares' => ['FOR SHARE', 'FOR SHARE', false];
        yield 'a foreign key check waits for a deletion' => ['FOR KEY SHARE', 'FOR UPDATE', true];
        yield 'a share waits for an update' => ['FOR SHARE', 'FOR NO KEY UPDATE', true];
        yield 'two updates' => ['FOR NO KEY UPDATE', 'FOR NO KEY UPDATE', true];
    }

    #[DataProvider('modes')]
    public function testOnlyConflictingModesWait(string $first, string $second, bool $conflict): void
    {
        $problems = self::conflicts([
            self::order('App\A::run', ['a' => $first], ['b' => 'FOR UPDATE']),
            self::order('App\B::run', ['b' => 'FOR UPDATE'], ['a' => $second]),
        ]);

        self::assertCount($conflict ? 1 : 0, $problems);
    }

    public function testAnAccountLockedBeforeKeepsItsOwnRowsApart(): void
    {
        $rows = [['watched_marks' => 'FOR UPDATE'], ['resume_positions' => 'FOR UPDATE']];
        $reversed = array_reverse($rows);
        $writer = self::order('App\A::run', ['users' => 'FOR KEY SHARE'], ...$rows);

        self::assertSame([], self::conflicts([$writer, self::order('App\B::run', ['users' => 'FOR UPDATE'], ...$reversed)]));

        // Two locks that pass each other keep nobody out.
        $passing = self::order('App\B::run', ['users' => 'FOR KEY SHARE'], ...$reversed);
        self::assertCount(1, self::conflicts([$writer, $passing]));

        // An account locked last keeps nobody out either.
        $late = self::order('App\A::run', ...[...$rows, ['users' => 'FOR UPDATE']]);
        self::assertCount(3, self::conflicts([$late, self::order('App\B::run', ['users' => 'FOR UPDATE'], ...$reversed)]));
    }

    public function testAnAccountDoesNotKeepAPartyJoinAndTheDeletionOfItsHostApart(): void
    {
        $join = self::order('App\JoinParty::__invoke', ['users' => 'FOR SHARE'], ['party_participants' => 'FOR UPDATE'], ['party_sessions' => 'FOR UPDATE']);
        $deletion = self::order(self::DELETION, ['users' => 'FOR NO KEY UPDATE'], ['party_sessions' => 'FOR UPDATE'], ['party_participants' => 'FOR UPDATE']);

        self::assertCount(1, self::conflicts([$join, $deletion]));
    }

    public function testTheTablesOfOneDeleteCountAsLockedInAnyOrder(): void
    {
        $delete = self::order('App\DeleteRoom::run', ['rooms' => 'FOR UPDATE'], ['items' => 'FOR UPDATE', 'members' => 'FOR UPDATE']);

        self::assertCount(1, self::conflicts([$delete, self::order('App\A::run', ['items' => 'FOR UPDATE'], ['members' => 'FOR UPDATE'])]));
        self::assertCount(1, self::conflicts([$delete, self::order('App\B::run', ['members' => 'FOR UPDATE'], ['items' => 'FOR UPDATE'])]));
        self::assertSame([], self::conflicts([$delete]), 'The same deletion keeps its order within one installation.');
    }

    public function testADeleteLocksARowBeforeTheRowsBelowIt(): void
    {
        $delete = self::order('App\DeleteUser::run', ['users' => 'FOR UPDATE'], ['playlists' => 'FOR UPDATE', 'entries' => 'FOR UPDATE']);
        $save = self::order('App\SavePlaylist::run', ['playlists' => 'FOR UPDATE'], ['entries' => 'FOR UPDATE']);
        self::assertCount(1, self::conflicts([$delete, $save]));

        $delete['steps'][1]['after'] = ['entries' => ['playlists']];
        self::assertSame([], self::conflicts([$delete, $save]));
        self::assertCount(1, self::conflicts([$delete, self::order('App\MoveEntry::run', ['entries' => 'FOR UPDATE'], ['playlists' => 'FOR UPDATE'])]));
    }

    public function testARowKeepsTheRowsBelowItApartWithinADelete(): void
    {
        $delete = self::order('App\DeleteUser::run', ['users' => 'FOR UPDATE'], ['songs' => 'FOR UPDATE', 'albums' => 'FOR UPDATE', 'plays' => 'FOR UPDATE']);
        $move = [['songs' => 'FOR UPDATE'], ['plays' => 'FOR UPDATE']];
        $delete['steps'][1]['after'] = ['songs' => ['albums']];

        $tables = static fn(array $conflicts): array => array_map(static fn(array $conflict): array => [$conflict[0]['holds'], $conflict[1]['holds']], $conflicts);

        self::assertSame([['plays', 'songs']], $tables(self::conflicts([$delete, self::order('App\Move::run', ...$move)])));
        self::assertSame(
            [['albums', 'plays']],
            $tables(self::conflicts([$delete, self::order('App\Move::run', ['albums' => 'FOR UPDATE'], ...$move)])),
            'Both lock the album before its songs, but the deletion can reach a play first.',
        );
    }

    public function testATransactionThatLocksATableAgainInAStrongerModeCanBlockItself(): void
    {
        $upgrade = self::order('App\A::run', ['a' => 'FOR KEY SHARE'], ['b' => 'FOR UPDATE'], ['a' => 'FOR UPDATE']);

        self::assertCount(1, self::conflicts([$upgrade]));
    }

    public function testALockThatSkipsLockedRowsNeverWaits(): void
    {
        $claim = self::order('App\Claim::run', ['jobs' => 'FOR UPDATE'], ['leases' => 'FOR UPDATE']);
        $claim['steps'][1]['waits'] = false;

        self::assertSame([], self::conflicts([$claim, self::order('App\A::run', ['leases' => 'FOR UPDATE'], ['jobs' => 'FOR UPDATE'])]));
    }

    public function testAnUpsertOfOneRowDoesNotHoldAStoredRowWhileItChecksItsForeignKeys(): void
    {
        $upsert = self::order('App\Save::run', ['settings' => 'FOR NO KEY UPDATE'], ['users' => 'FOR KEY SHARE']);
        $deletion = self::order(self::DELETION, ['users' => 'FOR UPDATE'], ['settings' => 'FOR UPDATE']);
        self::assertCount(1, self::conflicts([$upsert, $deletion]));

        $upsert['steps'][1]['without'] = ['settings'];
        self::assertSame([], self::conflicts([$upsert, $deletion]));
    }

    public function testOrdersOfDifferentLanesAreCompared(): void
    {
        $reports = [
            self::report([self::order('App\A::run', ['a' => 'FOR UPDATE'], ['b' => 'FOR UPDATE'])]),
            self::report([self::order('App\B::run', ['b' => 'FOR UPDATE'], ['a' => 'FOR UPDATE'])]),
        ];

        self::assertCount(1, LockOrders::conflicts($reports));
        self::assertSame([], LockOrders::conflicts([]));
    }

    public function testAnEntryWithoutAConflictIsUnneeded(): void
    {
        $conflicts = self::conflicts([self::order(self::MOVE, ['watched_marks' => 'FOR UPDATE'], ['users' => 'FOR KEY SHARE']), self::deletion()]);
        $accepted = [['openers' => [self::MOVE, self::DELETION], 'tables' => [['watched_marks', 'users'], ['resume_positions', 'users']], 'reason' => 'The deletion tries again.']];

        self::assertSame(
            ['No transaction needs this accepted lock order any more: ' . self::MOVE . ' locks resume_positions and then users, ' . self::DELETION . ' the other way round'],
            LockOrders::unneeded($conflicts, $accepted),
        );
    }

    public function testAnEntryNeedsAReason(): void
    {
        $this->expectException(RuntimeException::class);
        LockOrders::problems([], [['openers' => ['App\A::run', 'App\B::run'], 'tables' => [['a', 'b']], 'reason' => ' ']]);
    }

    /** @return array{opener: string, steps: list<array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}>} */
    private static function deletion(): array
    {
        return self::order(self::DELETION, ['users' => 'FOR UPDATE'], ['resume_positions' => 'FOR UPDATE', 'watched_marks' => 'FOR UPDATE']);
    }

    /**
     * @param array<string, string> ...$steps
     * @return array{opener: string, steps: list<array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}>}
     */
    private static function order(string $opener, array ...$steps): array
    {
        return ['opener' => $opener, 'steps' => array_map(
            static fn(array $locks, int $index): array => ['source' => $opener . ' ' . $index, 'locks' => $locks, 'waits' => true, 'without' => [], 'after' => [], 'statement' => 'statement ' . ($index + 1)],
            array_values($steps),
            array_keys(array_values($steps)),
        )];
    }

    /**
     * @param list<array{opener: string, steps: list<array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}>}> $orders
     * @return array{orders: list<array{opener: string, steps: list<array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}>}>, owned: array<string, list<string>>, unread: array<string, string>}
     */
    private static function report(array $orders): array
    {
        return ['orders' => $orders, 'owned' => self::OWNED, 'unread' => []];
    }

    /**
     * @param list<array{opener: string, steps: list<array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}>}> $orders
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     */
    private static function conflicts(array $orders): array
    {
        return LockOrders::conflicts([self::report($orders)]);
    }
}
