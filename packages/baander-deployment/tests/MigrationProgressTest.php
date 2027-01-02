<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Deployment\Database\MigrationProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationProgressTest extends TestCase
{
    /** @return iterable<string,array{array<string,mixed>|null,string}> */
    public static function activities(): iterable
    {
        $session = ['state' => 'active', 'seconds' => 250, 'statement' => 'CREATE INDEX songs_title ON songs (title)', 'percent' => null, 'blocker' => null];
        yield 'a statement that PostgreSQL works on' => [['session' => $session],
            'PostgreSQL has worked for 4 minutes on this statement: "CREATE INDEX songs_title ON songs (title)".'];
        yield 'an index' => [['session' => ['percent' => 45] + $session],
            'PostgreSQL has worked for 4 minutes on an index and has read 45 % of the table: "CREATE INDEX songs_title ON songs (title)".'];
        yield 'a wait for a lock' => [['session' => ['blocker' => ['pid' => 812, 'name' => 'pg_dump', 'seconds' => 5400, 'waited' => 120]] + $session],
            'For 2 minutes they have waited for a lock of session 812 (pg_dump), whose transaction began 1 hour 30 minutes ago. The waiting statement: "CREATE INDEX songs_title ON songs (title)".'];
        yield 'work in the program' => [['session' => ['state' => 'idle in transaction', 'seconds' => 20] + $session],
            'For less than a minute PostgreSQL has waited for the migration program, which works between two statements. The last one: "CREATE INDEX songs_title ON songs (title)".'];
        yield 'no session' => [['session' => null], 'They have no session in PostgreSQL at the moment.'];
        yield 'no answer' => [null, 'PostgreSQL did not say what it does.'];
    }

    /** @param array<string,mixed>|null $row */
    #[DataProvider('activities')]
    public function testTheOperatorReadsHowLongItTakesAndWhatPostgresDoes(?array $row, string $activity): void
    {
        $lines = [];
        $progress = new MigrationProgress(static fn(string $sql): ?array => $row, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $progress->report(3_720.4);
        self::assertSame(['The database migrations have run for 1 hour 2 minutes. ' . $activity], $lines);
    }

    /** The advice not to interrupt them belongs to the first line; repeated every minute, it would hide the news. */
    public function testOnlyTheFirstLineSaysThatNothingStopsTheMigrations(): void
    {
        $lines = [];
        $watch = new MigrationProgress(static fn(string $sql): never => throw new \RuntimeException('PostgreSQL is away.'), static function (string $line) use (&$lines): void {
            $lines[] = $line;
        })->watch();
        ($watch->look)($watch->everySeconds);
        ($watch->look)(2 * $watch->everySeconds + 3);
        self::assertSame('The database migrations have run for 1 minute. PostgreSQL did not say what it does.'
            . ' They have no time limit. Let them end: an interrupted migration is rolled back and starts from its beginning next time.', $lines[0]);
        self::assertSame('The database migrations have run for 2 minutes. PostgreSQL did not say what it does.', $lines[1]);
    }

    public function testARehearsalSaysThatItRunsOnACopy(): void
    {
        $lines = [];
        new MigrationProgress(static fn(string $sql): ?array => null, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, rehearsal: true)->report(60.0);
        self::assertSame(['The rehearsal of the database migrations has run for 1 minute. PostgreSQL did not say what it does.'
            . ' They have no time limit. They run on a copy of the database, so an interruption changes nothing.'], $lines);
    }
}
