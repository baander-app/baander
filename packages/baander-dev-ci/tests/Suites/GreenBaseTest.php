<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\DevCi\Suites\CiRun;
use Baander\DevCi\Suites\GitHistory;
use Baander\DevCi\Suites\GreenBase;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GreenBaseTest extends TestCase
{
    private const string MISSING = 'f00dfacef00dfacef00dfacef00dfacef00dface';

    private string $repository;
    private EngineExecutor $executor;
    private GitHistory $history;
    /** @var array<string,string> commit by name */
    private array $commits = [];

    protected function setUp(): void
    {
        $this->repository = sys_get_temp_dir() . '/baander-green-base-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->repository);
        $this->executor = new EngineExecutor(new ExecutionContext([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->repository,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Baander CI',
            'GIT_AUTHOR_EMAIL' => 'ci@baander.app',
            'GIT_COMMITTER_NAME' => 'Baander CI',
            'GIT_COMMITTER_EMAIL' => 'ci@baander.app',
        ], $this->repository));
        $this->history = new GitHistory($this->executor, $this->repository);
        $this->git('init', '--quiet', '--initial-branch=master');
        $this->commit('root', ['relay/tools/old.py' => "print('old')\n", 'src/Kernel.php' => "<?php\n"]);
        $this->commit('older', ['src/Older.php' => "<?php\n"]);
        $this->commit('newer', ['src/Newer.php' => "<?php\n"]);
        $this->git('checkout', '--quiet', '-b', 'side', $this->commits['root']);
        $this->commit('side', ['src/Side.php' => "<?php\n"]);
        $this->git('checkout', '--quiet', 'master');
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Collector::remove($this->repository);
    }

    private function git(string ...$arguments): string
    {
        return $this->executor->run(new ProcessSpec(['git', '-C', $this->repository, ...$arguments]))->stdout;
    }

    /** @param array<string,string|null> $files contents by path; null deletes */
    private function commit(string $name, array $files): void
    {
        foreach ($files as $path => $contents) {
            if ($contents === null) {
                $this->git('rm', '--quiet', $path);
                continue;
            }
            if (!is_dir(dirname($this->repository . '/' . $path))) {
                mkdir(dirname($this->repository . '/' . $path), 0700, true);
            }
            file_put_contents($this->repository . '/' . $path, $contents);
            $this->git('add', $path);
        }
        $this->git('commit', '--quiet', '-m', $name);
        $this->commits[$name] = trim($this->git('rev-parse', 'HEAD'));
    }

    private static function ciRun(string $id, string $sha, string $event = 'push', string $branch = 'master', bool $succeeded = true, bool $local = true, int $updated = 100): CiRun
    {
        return new CiRun($id, $sha, $event, $branch, true, $succeeded, $local, $updated - 10, $updated);
    }

    /**
     * @param list<list<CiRun>> $pages
     * @param list<int> $read the pages the finder asked for
     */
    private function finder(array $pages, int $limit = GreenBase::PAGES, array &$read = []): GreenBase
    {
        $read = [];
        return new GreenBase(
            static function (int $page) use ($pages, &$read): array {
                $read[] = $page;
                return $pages[$page - 1] ?? [];
            },
            $this->history->contains(...),
            $limit,
        );
    }

    public function testTheFinderPassesOverRunsThatAreNoAncestorOrMissingAndTakesTheNewestAncestor(): void
    {
        $verdict = $this->finder([[
            self::ciRun('5', $this->commits['side']),
            self::ciRun('4', self::MISSING),
            self::ciRun('3', $this->commits['older']),
            self::ciRun('2', $this->commits['root']),
        ]])->find($this->commits['newer']);
        self::assertSame('3', $verdict->run?->id);
        self::assertCount(2, $verdict->passedOver);
        self::assertStringContainsString('run 5 (push) at ' . substr($this->commits['side'], 0, 12) . ' is not an ancestor', $verdict->passedOver[0]);
        self::assertStringContainsString('run 4 (push) at f00dfacef00d', $verdict->passedOver[1]);
    }

    public function testTheFinderSkipsRunsThatCannotBeABaseAndNeverTheCurrentRun(): void
    {
        $verdict = $this->finder([[
            self::ciRun('9', $this->commits['newer']),
            self::ciRun('8', $this->commits['newer'], succeeded: false),
            self::ciRun('7', $this->commits['newer'], event: 'pull_request'),
            self::ciRun('6', $this->commits['newer'], local: false),
            self::ciRun('5', $this->commits['newer'], branch: 'side'),
            self::ciRun('4', $this->commits['older'], event: 'schedule'),
        ]])->find($this->commits['newer'], '9');
        self::assertSame('4', $verdict->run?->id);
        self::assertSame([], $verdict->passedOver);
    }

    public function testTheFinderAcceptsAForgejoScheduledRunWhoseRefIsTheBareBranchName(): void
    {
        $verdict = $this->finder([[
            self::ciRun('3', $this->commits['older'], event: 'schedule', branch: 'master'),
            self::ciRun('2', $this->commits['root'], event: 'workflow_dispatch', branch: 'refs/heads/master'),
        ]])->find($this->commits['newer']);
        self::assertSame('3', $verdict->run?->id);
        self::assertTrue(self::ciRun('2', $this->commits['root'], event: 'workflow_dispatch', branch: 'refs/heads/master')->green());
    }

    public function testTheFinderGivesUpAfterItsPageLimit(): void
    {
        $page = [self::ciRun('1', $this->commits['side'])];
        $read = [];
        $verdict = $this->finder([$page, $page, $page, [self::ciRun('0', $this->commits['root'])]], 3, $read)->find($this->commits['newer']);
        self::assertNull($verdict->run);
        self::assertSame([1, 2, 3], $read);
        self::assertSame('no successful master run read is an ancestor of ' . substr($this->commits['newer'], 0, 12), $verdict->reason);
    }

    public function testTheFinderStopsAtAnEmptyPage(): void
    {
        $read = [];
        $verdict = $this->finder([[self::ciRun('1', $this->commits['side'])], []], 4, $read)->find($this->commits['newer']);
        self::assertNull($verdict->run);
        self::assertSame([1, 2], $read);
    }

    public function testAnApiErrorLeavesNoBaseWithItsReason(): void
    {
        $finder = new GreenBase(static fn(int $page): array => throw new RuntimeException('The runs API answered HTTP 502 for /repos.'), $this->history->contains(...));
        $verdict = $finder->find($this->commits['newer']);
        self::assertNull($verdict->run);
        self::assertSame('the runs API failed: The runs API answered HTTP 502 for /repos.', $verdict->reason);
    }

    public function testAReplayCutOffPassesOverRunsThatFinishedLater(): void
    {
        $verdict = $this->finder([[
            self::ciRun('3', $this->commits['newer'], updated: 300),
            self::ciRun('2', $this->commits['older'], updated: 200),
        ]])->find($this->commits['newer'], null, 250);
        self::assertSame('2', $verdict->run?->id);
    }

    public function testABaseEqualToTheHeadChangesNothing(): void
    {
        self::assertSame([], $this->history->changed($this->commits['newer'], $this->commits['newer']));
    }

    public function testADeletionListsTheDeletedPathAndARenameListsBothNames(): void
    {
        $this->commit('rename', ['relay/tools/old.py' => null, 'src/Moved.php' => "print('old')\n"]);
        $this->git('mv', 'src/Kernel.php', 'src/Renamed.php');
        $this->git('commit', '--quiet', '-m', 'pure rename');
        $head = trim($this->git('rev-parse', 'HEAD'));
        self::assertSame(
            ['relay/tools/old.py', 'src/Kernel.php', 'src/Moved.php', 'src/Renamed.php'],
            $this->history->changed($this->commits['newer'], $head),
        );
    }

    public function testWithoutAHeadTheWorkingTreeAndUntrackedFilesCount(): void
    {
        file_put_contents($this->repository . '/src/Kernel.php', "<?php // changed\n");
        file_put_contents($this->repository . '/untracked.txt', "new\n");
        file_put_contents($this->repository . '/.gitignore', "ignored.txt\n");
        file_put_contents($this->repository . '/ignored.txt', "ignored\n");
        self::assertSame(
            ['.gitignore', 'src/Kernel.php', 'src/Newer.php', 'untracked.txt'],
            $this->history->changed($this->commits['older']),
        );
    }

    public function testAnUnknownRevisionFailsAndAMissingObjectIsNoAncestor(): void
    {
        self::assertFalse($this->history->contains(self::MISSING, $this->commits['newer']));
        self::assertTrue($this->history->contains($this->commits['older'], $this->commits['newer']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown revision: no-such-ref');
        $this->history->commit('no-such-ref');
    }
}
