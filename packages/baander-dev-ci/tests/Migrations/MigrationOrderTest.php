<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Migrations;

use Baander\DevCi\Migrations\MigrationOrder;
use Baander\DevCi\Suites\GitHistory;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;

final class MigrationOrderTest extends TestCase
{
    private string $repository;
    private EngineExecutor $executor;

    protected function setUp(): void
    {
        $this->repository = sys_get_temp_dir() . '/baander-migration-order-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->repository . '/migrations');
        $this->executor = new EngineExecutor(new ExecutionContext([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->repository,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Baander CI',
            'GIT_AUTHOR_EMAIL' => 'ci@baander.app',
            'GIT_COMMITTER_NAME' => 'Baander CI',
            'GIT_COMMITTER_EMAIL' => 'ci@baander.app',
        ], $this->repository));
        $this->git('init', '--quiet', '--initial-branch=master');
        $this->write('20270101120000');
        $this->git('add', '.');
        $this->git('commit', '--quiet', '--message=root');
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Collector::remove($this->repository);
    }

    public function testAMigrationThatSortsBeforeALandedOneIsNamed(): void
    {
        $this->git('checkout', '--quiet', '-b', 'work');
        $this->write('20270101130000');
        $this->git('add', '.');
        $this->git('commit', '--quiet', '--message=work');
        $this->write('20270101150000');

        self::assertSame(['latest' => 'Version20270101120000', 'early' => []], $this->order());

        $this->git('checkout', '--quiet', 'master');
        $this->write('20270101140000');
        $this->git('add', 'migrations/Version20270101140000.php');
        $this->git('commit', '--quiet', '--message=landed first');
        $this->git('checkout', '--quiet', 'work');

        self::assertSame(['latest' => 'Version20270101140000', 'early' => ['Version20270101130000']], $this->order());
    }

    public function testAChangedMigrationAndOtherFilesAreNoNewMigrations(): void
    {
        file_put_contents($this->repository . '/migrations/Version20270101120000.php', "<?php\n\n");
        file_put_contents($this->repository . '/migrations/README.md', "Migrations\n");

        self::assertSame(['latest' => 'Version20270101120000', 'early' => []], $this->order());
    }

    /** @return array{latest: ?string, early: list<string>} */
    private function order(): array
    {
        return new MigrationOrder(new GitHistory($this->executor, $this->repository))->check('master');
    }

    private function write(string $version): void
    {
        file_put_contents($this->repository . '/migrations/Version' . $version . '.php', "<?php\n");
    }

    private function git(string ...$arguments): void
    {
        $this->executor->run(new ProcessSpec(['git', '-C', $this->repository, ...$arguments]));
    }
}
