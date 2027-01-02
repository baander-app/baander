<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Tests\Support\Doctrine\PgroongaCleanupScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * PGroonga keeps a search index's data in Groonga objects outside PostgreSQL's catalog, and a
 * dropped index or throwaway schema leaves them behind. PGroonga's cleanup removes them: `VACUUM`
 * or `ANALYZE` of a table with a PGroonga index runs it, and so do autovacuum and
 * `pgroonga_vacuum()`. Nothing keeps two cleanups apart, and two that run at once collide over the
 * same leftover objects and fail with "failed to remove column". A test that runs a cleanup
 * therefore calls `PgroongaLeftovers::clear()` before it, in the same function. The helper removes
 * the leftovers while it holds locks that autovacuum skips rather than waits for, so the test's own
 * cleanup finds nothing left to collide over. A cleanup that reaches no table with a PGroonga index,
 * or that sits in a data provider whose test calls the helper before it runs the cleanup, is
 * reviewed into the list below instead.
 */
final class PgroongaCleanupConventionTest extends TestCase
{
    /** The helper runs the one cleanup that holds the locks autovacuum skips. */
    private const string HELPER = 'tests/Support/Doctrine/PgroongaLeftovers.php';

    /**
     * Reviewed cleanups that no helper call precedes in their function: path => number of statements.
     * Add an entry only after checking that each such cleanup reaches no table with a PGroonga index,
     * never runs, or runs only in a test that calls the helper before it.
     */
    private const array REVIEWED_CLEANUPS = [
        // `ANALYZE users`; users has no PGroonga index.
        'tests/Functional/Auth/UserEmailLookupTest.php' => 1,
        // `ANALYZE transcode_jobs`; transcode_jobs has no PGroonga index.
        'tests/Integration/CoveredIndexPersistenceTest.php' => 1,
        // The data provider's ANALYZE, VACUUM and pgroonga_vacuum(), which the test runs after
        // PgroongaLeftovers::clear(), and its keys 'analyze' and 'vacuum', which the scan reads as statements.
        'tests/Integration/PgroongaUncommittedIndexTest.php' => 5,
        // `ANALYZE scheduled_jobs`; scheduled_jobs has no PGroonga index.
        'tests/Integration/FixtureSchemaTest.php' => 1,
        // `ANALYZE songs` on the test's own copy of songs, made without its PGroonga index.
        'tests/Integration/RetagLockOrderTest.php' => 1,
        // `ANALYZE media_activities`; media_activities has no PGroonga index.
        'tests/Integration/StaleAlbumsReadQueryTest.php' => 1,
        // `ANALYZE media_activities` too.
        'tests/Integration/LiveUpdates/StatementCaptureTest.php' => 1,
        // Analyzes five playback tables, none of which has a PGroonga index.
        'tests/Fixtures/Session/playback-snapshot-cost.php' => 1,
        // `ANALYZE audio_rendition_runtime`; audio_rendition_runtime has no PGroonga index.
        'tests/Integration/Transcode/AudioRenditionQueueTest.php' => 1,
        // Two `ANALYZE disc_menu_sessions`, before the purge's and the lapsed failure's plans;
        // disc_menu_sessions has no PGroonga index.
        'tests/Integration/Transcode/DiscMenuSessionStoreTest.php' => 2,
        // The fixture below that calls the cleanup function: source this test reads and never runs.
        'tests/Unit/Shared/Infrastructure/Doctrine/PgroongaCleanupConventionTest.php' => 1,
    ];

    private ?string $tree = null;

    protected function tearDown(): void
    {
        if ($this->tree !== null) {
            (new Filesystem())->remove($this->tree);
        }
    }

    public function testEveryCleanupInTheTestsClearsLeftoversFirstOrIsReviewed(): void
    {
        $violations = PgroongaCleanupScanner::scan(dirname(__DIR__, 5), 'tests', self::REVIEWED_CLEANUPS, self::HELPER);

        self::assertSame([], $violations, implode("\n", [
            ...$violations,
            'Call PgroongaLeftovers::clear() before the cleanup in the same function, or review the file into PgroongaCleanupConventionTest::REVIEWED_CLEANUPS with its count and a reason.',
        ]));
    }

    /** @return iterable<string, array{string}> */
    public static function cleanups(): iterable
    {
        yield 'upper-case table analysis' => ["\$connection->executeStatement('ANALYZE songs');"];
        yield 'lower-case table analysis' => ["\$connection->executeStatement('analyze albums');"];
        yield 'table vacuumed and analyzed' => ["\$connection->executeStatement('VACUUM ANALYZE artists');"];
        yield 'cleanup function' => ["\$connection->fetchOne('SELECT pgroonga_vacuum()');"];
        yield 'concatenated table name' => ["\$connection->executeStatement('ANALYZE ' . \$table);"];
    }

    #[DataProvider('cleanups')]
    public function testACleanupWithoutClearingLeftoversFails(string $statement): void
    {
        $violations = PgroongaCleanupScanner::scanSource('tests/Probe.php', "<?php\n" . $statement . "\n");

        self::assertCount(1, $violations, implode("\n", $violations));
        self::assertStringStartsWith('tests/Probe.php:2:', $violations[0]);
        self::assertStringContainsString('PgroongaLeftovers::clear()', $violations[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function statementsWithoutCleanup(): iterable
    {
        yield 'explain with options' => ["\$connection->fetchOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT * FROM songs');"];
        yield 'explain analyze' => ["\$connection->fetchAllAssociative('EXPLAIN ANALYZE SELECT * FROM albums');"];
        yield 'CI step name' => ["\$step = ['registry-static-quality', 'Analyze registry and verify direct dependency licenses'];"];
        yield 'comment' => ["// ANALYZE songs\n/** VACUUM albums */\n\$x = 1;"];
    }

    #[DataProvider('statementsWithoutCleanup')]
    public function testAStatementWithoutCleanupPasses(string $statement): void
    {
        self::assertSame([], PgroongaCleanupScanner::scanSource('tests/Probe.php', "<?php\n" . $statement . "\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function clearedCleanups(): iterable
    {
        yield 'method' => ["final class Probe\n{\n    public function test(\$c): void\n    {\n        PgroongaLeftovers::clear(\$c);\n        \$c->executeStatement('ANALYZE songs');\n    }\n}"];
        yield 'closure' => ["\$test = static function (\$c): void {\n    PgroongaLeftovers::clear(\$c);\n    \$c->executeStatement('ANALYZE songs');\n};"];
        yield 'code outside any function' => ["PgroongaLeftovers::clear(\$connection);\n\$connection->executeStatement('ANALYZE songs');"];
        yield 'a string with a bracket of its own' => ["function probe(\$c): void\n{\n    PgroongaLeftovers::clear(\$c);\n    \$c->executeStatement(\"INSERT INTO songs VALUES ({\$c->id()})\");\n    \$c->executeStatement('ANALYZE songs');\n}"];
    }

    #[DataProvider('clearedCleanups')]
    public function testACleanupAfterAClearCallInTheSameFunctionPasses(string $code): void
    {
        self::assertSame([], PgroongaCleanupScanner::scanSource('tests/Probe.php', "<?php\n" . $code . "\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function cleanupsWithoutAClearCallBeforeThemInTheirFunction(): iterable
    {
        yield 'another method of a clearing class' => ["final class Probe\n{\n    public function clears(\$c): void\n    {\n        PgroongaLeftovers::clear(\$c);\n    }\n\n    public function analyzes(\$c): void\n    {\n        \$c->executeStatement('ANALYZE songs');\n    }\n}"];
        yield 'cleanup before the call' => ["function probe(\$c): void\n{\n    \$c->executeStatement('ANALYZE songs');\n    PgroongaLeftovers::clear(\$c);\n}"];
        yield 'arrow function inside the clearing function' => ["function probe(\$c): void\n{\n    PgroongaLeftovers::clear(\$c);\n    \$run = fn (\$t) => \$c->executeStatement('ANALYZE ' . \$t);\n}"];
        yield 'call inside a closure' => ["\$c->transactional(static fn (\$c) => PgroongaLeftovers::clear(\$c));\n\$c->executeStatement('ANALYZE songs');"];
        yield 'call named only in a comment' => ["// PgroongaLeftovers::clear(\$connection);\n\$connection->executeStatement('ANALYZE songs');"];
    }

    #[DataProvider('cleanupsWithoutAClearCallBeforeThemInTheirFunction')]
    public function testACleanupWithoutAClearCallBeforeItInItsFunctionFails(string $code): void
    {
        $violations = PgroongaCleanupScanner::scanSource('tests/Probe.php', "<?php\n" . $code . "\n");

        self::assertCount(1, $violations, implode("\n", $violations));
        self::assertStringContainsString('PgroongaLeftovers::clear()', $violations[0]);
    }

    public function testADataProvidersCleanupsThatAClearingTestRunsPassAtTheirReviewedCount(): void
    {
        $source = "<?php\nfinal class Probe\n{\n    public static function cleanups(): iterable\n    {\n        yield ['ANALYZE songs'];\n        yield ['VACUUM songs'];\n    }\n\n"
            . "    public function test(\$c, string \$cleanup): void\n    {\n        PgroongaLeftovers::clear(\$c);\n        \$c->executeStatement(\$cleanup);\n    }\n}\n";

        self::assertSame([], PgroongaCleanupScanner::scanSource('tests/Probe.php', $source, 2));
        self::assertCount(2, PgroongaCleanupScanner::scanSource('tests/Probe.php', $source), 'The test\'s clear() call covers no other function.');
    }

    public function testAReviewedCountCoversExactlyThatManyCleanups(): void
    {
        $once = "<?php\n\$connection->executeStatement('ANALYZE songs');\n";
        $twice = $once . "\$connection->executeStatement('ANALYZE albums');\n";

        self::assertSame([], PgroongaCleanupScanner::scanSource('tests/Probe.php', $once, 1));
        self::assertCount(1, PgroongaCleanupScanner::scanSource('tests/Probe.php', $once), 'An unreviewed cleanup fails.');
        self::assertCount(2, PgroongaCleanupScanner::scanSource('tests/Probe.php', $twice, 1), 'One cleanup more than the reviewed count fails.');
        self::assertCount(1, PgroongaCleanupScanner::scanSource('tests/Probe.php', $once, 2), 'A count above the file\'s cleanups fails.');
    }

    public function testTheScanSkipsTheHelperAndDependenciesAndReportsReviewsOfMissingFiles(): void
    {
        $this->tree = sys_get_temp_dir() . '/pgroonga-cleanup-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        $cleanup = "<?php\n\$connection->executeStatement('VACUUM');\n";
        $filesystem->dumpFile($this->tree . '/tests/Support/Doctrine/PgroongaLeftovers.php', $cleanup);
        $filesystem->dumpFile($this->tree . '/tests/node_modules/package/probe.php', $cleanup);
        $filesystem->dumpFile($this->tree . '/tests/Probe.php', $cleanup);

        $violations = PgroongaCleanupScanner::scan($this->tree, 'tests', ['tests/Gone.php' => 1], 'tests/Support/Doctrine/PgroongaLeftovers.php');

        self::assertCount(2, $violations, implode("\n", $violations));
        self::assertStringStartsWith('tests/Probe.php:2:', $violations[0]);
        self::assertStringStartsWith('tests/Gone.php:', $violations[1]);
    }
}
