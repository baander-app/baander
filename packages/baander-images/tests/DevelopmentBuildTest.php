<?php

declare(strict_types=1);

namespace Baander\Images\Tests;

use Baander\DevEnvironment\WorkflowError;
use Baander\Images\Build\Source;
use Baander\Images\Build\SourceUnavailable;
use Baander\Images\Inventory\InventoryError;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\TestCase;

final class DevelopmentBuildTest extends TestCase
{
    private string $root;
    private string $repo;
    private DevelopmentCommandExecutor $runner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-source-' . bin2hex(random_bytes(8));
        $this->repo = $this->root . '/repo';
        mkdir($this->repo . '/src', 0700, true);
        $this->runner = new DevelopmentCommandExecutor();
        $this->git(['init', '-b', 'master']);
        $this->git(['config', 'user.email', 'dev@baander.app']);
        $this->git(['config', 'user.name', 'Development fixture']);
        file_put_contents($this->repo . '/src/code.php', 'original');
        file_put_contents($this->repo . '/.env.example', 'APP_SECRET=template');
        file_put_contents($this->repo . '/.gitignore', "/.env\n.env.local\nvar/\n");
        file_put_contents($this->repo . '/execute', '#!/bin/sh');
        chmod($this->repo . '/execute', 0755);
        symlink('src/code.php', $this->repo . '/linked');
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'fixture']);
    }

    protected function tearDown(): void
    {
        $this->runner->execute(['rm', '-rf', '--', $this->root]);
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        return trim($this->runner->execute(['git', ...$args], cwd: $this->repo)->stdout);
    }

    public function testPreviewCapturesEditsWithoutSecretsAndHasStableDigest(): void
    {
        file_put_contents($this->repo . '/src/code.php', 'edited');
        file_put_contents($this->repo . '/src/new.php', 'new');
        file_put_contents($this->repo . '/.env', 'APP_SECRET=actual-secret');
        file_put_contents($this->repo . '/.env.local', 'private');
        mkdir($this->repo . '/var');
        file_put_contents($this->repo . '/var/state', 'state');
        $first = Source::snapshotWorktree($this->runner, $this->repo, $this->root . '/snapshot');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $first);
        self::assertSame('edited', file_get_contents($this->root . '/snapshot/src/code.php'));
        self::assertFileDoesNotExist($this->root . '/snapshot/.env');
        self::assertSame('APP_SECRET=template', file_get_contents($this->root . '/snapshot/.env.example'));
        self::assertFileDoesNotExist($this->root . '/snapshot/.env.local');
        self::assertDirectoryDoesNotExist($this->root . '/snapshot/var');
        self::assertDirectoryDoesNotExist($this->root . '/snapshot/.git');
        self::assertSame('src/code.php', readlink($this->root . '/snapshot/linked'));
        self::assertSame(0755, fileperms($this->root . '/snapshot/execute') & 0777);
        file_put_contents($this->repo . '/.env', 'APP_SECRET=changed-private-value');
        self::assertSame($first, Source::snapshotWorktree($this->runner, $this->repo, null));
        file_put_contents($this->repo . '/src/code.php', 'newer');
        self::assertNotSame($first, Source::snapshotWorktree($this->runner, $this->repo, null));
    }

    public function testSnapshotExcludesRootEnvironmentEvenWhenStillIndexed(): void
    {
        file_put_contents($this->repo . '/.env', 'APP_SECRET=private-indexed-value');
        $this->git(['add', '--force', '.env']);
        $this->git(['commit', '-m', 'indexed environment fixture']);

        $digest = Source::snapshotWorktree($this->runner, $this->repo, $this->root . '/snapshot');

        self::assertFileDoesNotExist($this->root . '/snapshot/.env');
        self::assertSame('APP_SECRET=private-indexed-value', file_get_contents($this->repo . '/.env'));
        file_put_contents($this->repo . '/.env', 'APP_SECRET=another-private-value');
        self::assertSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
    }

    public function testFreshCheckoutSnapshotUsesTheExampleWithoutALocalEnvironment(): void
    {
        self::assertFileDoesNotExist($this->repo . '/.env');
        $digest = Source::snapshotWorktree($this->runner, $this->repo, $this->root . '/snapshot');

        self::assertFileDoesNotExist($this->root . '/snapshot/.env');
        self::assertSame('APP_SECRET=template', file_get_contents($this->root . '/snapshot/.env.example'));
        file_put_contents($this->repo . '/.env.example', 'APP_SECRET=changed-template');
        self::assertNotSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
    }

    public function testSnapshotExcludesTrackedLocalConfigurationWithoutChangingItsDigest(): void
    {
        file_put_contents($this->repo . '/dev.local.json', '{"libraries":[]}');
        file_put_contents($this->repo . '/dev.local.example.json', '{"libraries":[]}');
        $this->git(['add', 'dev.local.json', 'dev.local.example.json']);
        $snapshot = $this->root . '/snapshot';
        $digest = Source::snapshotWorktree($this->runner, $this->repo, $snapshot);
        self::assertFileDoesNotExist($snapshot . '/dev.local.json');
        self::assertSame('{"libraries":[]}', file_get_contents($snapshot . '/dev.local.example.json'));
        file_put_contents($this->repo . '/dev.local.json', 'changed private host paths');
        self::assertSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
    }

    public function testSnapshotSourcesRemainReadableUnderARestrictiveUmask(): void
    {
        mkdir($this->repo . '/packages/bundle/src', 0750, true);
        foreach (['packages', 'packages/bundle', 'packages/bundle/src'] as $directory) {
            chmod($this->repo . '/' . $directory, 0750);
        }
        file_put_contents($this->repo . '/packages/bundle/src/functions.php', '<?php');
        chmod($this->repo . '/packages/bundle/src/functions.php', 0600);
        chmod($this->repo . '/execute', 0700);
        $snapshot = $this->root . '/snapshot';
        $previousUmask = umask(0077);
        try {
            $digest = Source::snapshotWorktree($this->runner, $this->repo, $snapshot);
            self::assertSame(0077, umask());
        } finally {
            umask($previousUmask);
        }

        self::assertSame(0700, fileperms($snapshot) & 0777);
        foreach (['packages', 'packages/bundle', 'packages/bundle/src'] as $directory) {
            self::assertSame(0755, fileperms($snapshot . '/' . $directory) & 0777);
            self::assertSame(0750, fileperms($this->repo . '/' . $directory) & 0777);
        }
        self::assertSame(0644, fileperms($snapshot . '/packages/bundle/src/functions.php') & 0777);
        self::assertSame(0600, fileperms($this->repo . '/packages/bundle/src/functions.php') & 0777);
        self::assertSame(0755, fileperms($snapshot . '/execute') & 0777);
        self::assertSame(0700, fileperms($this->repo . '/execute') & 0777);
        self::assertSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
    }

    public function testExternalSymlinkIsRejected(): void
    {
        symlink($this->root, $this->repo . '/src/escape');
        $this->expectException(\RuntimeException::class);
        Source::snapshotWorktree($this->runner, $this->repo, $this->root . '/snapshot');
    }

    public function testSnapshotRetainsGoVendorNoticesWithoutComposerDependencies(): void
    {
        $notice = 'relay/third_party/inventory/go/licenses/toolchain/src/vendor/golang.org/x/tools/LICENSE';
        $dependencies = ['vendor/autoload.php', 'scripts/vendor/autoload.php', 'relay/vendor/autoload.php'];
        foreach ([$notice, ...$dependencies] as $relative) {
            $path = $this->repo . '/' . $relative;
            mkdir(dirname($path), 0700, true);
            file_put_contents($path, $relative);
        }

        $snapshot = $this->root . '/snapshot';
        Source::snapshotWorktree($this->runner, $this->repo, $snapshot);
        self::assertSame($notice, file_get_contents($snapshot . '/' . $notice));
        foreach ($dependencies as $relative) {
            self::assertFileDoesNotExist($snapshot . '/' . $relative);
        }
    }

    public function testSnapshotIncludesOnlyTheExecutableProseAuditWithinAgentFiles(): void
    {
        $relative = '.agents/skills/prose-fix/scripts/audit_rewrite.php';
        $helper = $this->repo . '/' . $relative;
        mkdir(dirname($helper), 0700, true);
        copy(dirname(__DIR__, 3) . '/' . $relative, $helper);
        chmod($helper, 0750);
        $secrets = [
            '.agents/session-state.json',
            '.agents/skills/prose-fix/scripts/audit_rewrite.php.local',
            '.agents/skills/prose-fix/scripts/private.php',
            '.agents/skills/other/scripts/audit_rewrite.php',
            '.codex/state.json',
        ];
        foreach ($secrets as $secret) {
            $path = $this->repo . '/' . $secret;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, 'private agent state');
        }
        $this->git(['add', $relative, '.agents/session-state.json']);
        $snapshot = $this->root . '/snapshot';
        $digest = Source::snapshotWorktree($this->runner, $this->repo, $snapshot);
        self::assertSame(file_get_contents($helper), file_get_contents($snapshot . '/' . $relative));
        self::assertSame(0755, fileperms($snapshot . '/' . $relative) & 0777);
        self::assertSame(0750, fileperms($helper) & 0777);
        foreach ($secrets as $secret) {
            self::assertFileDoesNotExist($snapshot . '/' . $secret);
        }
        file_put_contents($this->repo . '/.agents/session-state.json', 'changed private state');
        self::assertSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
        file_put_contents($helper, "\n// changed worktree helper\n", FILE_APPEND);
        self::assertNotSame($digest, Source::snapshotWorktree($this->runner, $this->repo, null));
        rename($this->repo . '/.agents', $this->root . '/original-agents');
        $baseline = $this->root . '/baseline.md';
        file_put_contents($baseline, "# Fixture\n\nKeep `publicId` and 32 bytes.\n");
        $result = $this->runner->execute([PHP_BINARY, $snapshot . '/' . $relative, $baseline, $baseline]);
        self::assertStringContainsString('structural lines: identical', $result->stdout);
    }

    public function testAllowedAuditPathCannotReadThroughASymlinkedAgentDirectory(): void
    {
        $directory = $this->repo . '/.agents/skills/prose-fix/scripts';
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/audit_rewrite.php', 'tracked helper');
        $this->git(['add', '.agents']);
        unlink($directory . '/audit_rewrite.php');
        rmdir($directory);
        $private = $this->root . '/private-agent-state';
        mkdir($private, 0700);
        file_put_contents($private . '/audit_rewrite.php', 'private secret');
        symlink($private, $directory);
        $this->expectExceptionMessage('without symlink components');
        Source::snapshotWorktree($this->runner, $this->repo, null);
    }

    public function testDanglingExternalAndCyclicSymlinksAreRejected(): void
    {
        foreach (['../../missing-outside', 'escape'] as $link) {
            symlink($link, $this->repo . '/src/escape');
            try {
                Source::snapshotWorktree($this->runner, $this->repo, null);
                self::fail('Expected symlink refusal');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('symlink', $error->getMessage());
            } finally {
                unlink($this->repo . '/src/escape');
            }
        }
    }

    public function testManagedCheckoutExportsRemoteCommitWithModesAndLinks(): void
    {
        $revision = $this->git(['rev-parse', 'HEAD']);
        file_put_contents($this->repo . '/src/code.php', 'dirty');
        [$source, $resolved] = Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/release');
        self::assertSame($revision, $resolved);
        self::assertSame('original', file_get_contents($source . '/src/code.php'));
        self::assertSame('dirty', file_get_contents($this->repo . '/src/code.php'));
        self::assertSame(0111, fileperms($source . '/execute') & 0111);
        self::assertSame('src/code.php', readlink($source . '/linked'));
    }

    public function testPartialCloneIsRemovedAndRetrySucceeds(): void
    {
        $runner = new class extends DevelopmentCommandExecutor {
            public function execute(
                array $arguments,
                ?string $cwd = null,
                ?array $env = null,
                ?string $input = null,
                ?float $timeout = 120,
                bool $check = true,
                ?string $logPath = null,
                bool $interactive = false,
            ): ProcessResult {
                if (array_slice($arguments, 0, 2) === ['git', 'clone']) {
                    mkdir($arguments[array_key_last($arguments)]);
                    throw new CommandFailure('transport interrupted', 1);
                }
                return parent::execute($arguments, $cwd, $env, $input, $timeout, $check, $logPath, $interactive);
            }
        };
        try {
            Source::checkoutRevision($runner, $this->repo, $this->root . '/managed', $this->root . '/release');
            self::fail('Expected source failure');
        } catch (SourceUnavailable) {
            self::assertDirectoryDoesNotExist($this->root . '/managed');
            self::assertSame([], glob($this->root . '/.clone-*'));
        }
        [, $revision] = Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/release');
        self::assertSame($this->git(['rev-parse', 'HEAD']), $revision);
    }

    public function testWrongManagedRemoteRemainsDeterministic(): void
    {
        Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/first');
        $this->expectExceptionMessage('different remote');
        Source::checkoutRevision($this->runner, $this->root . '/other', $this->root . '/managed', $this->root . '/release');
    }

    public function testTransientFetchRetainsCheckoutAndAllowsSameRevisionRetry(): void
    {
        Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/first');
        $runner = new class extends DevelopmentCommandExecutor {
            public function execute(
                array $arguments,
                ?string $cwd = null,
                ?array $env = null,
                ?string $input = null,
                ?float $timeout = 120,
                bool $check = true,
                ?string $logPath = null,
                bool $interactive = false,
            ): ProcessResult {
                if (array_slice($arguments, 0, 2) === ['git', 'fetch']) {
                    throw new CommandFailure('transport interrupted', 1);
                }
                return parent::execute($arguments, $cwd, $env, $input, $timeout, $check, $logPath, $interactive);
            }
        };
        try {
            Source::checkoutRevision($runner, $this->repo, $this->root . '/managed', $this->root . '/release');
            self::fail('Expected source failure');
        } catch (SourceUnavailable) {
            self::assertDirectoryExists($this->root . '/managed/.git');
            self::assertDirectoryDoesNotExist($this->root . '/release');
        }
        [, $revision] = Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/release');
        self::assertSame($this->git(['rev-parse', 'HEAD']), $revision);
    }

    public function testRemoteArchiveRefusesAbsoluteLinksBeforeExtractingFiles(): void
    {
        symlink('/outside-worktree', $this->repo . '/absolute-link');
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'absolute symlink fixture']);
        try {
            Source::checkoutRevision($this->runner, $this->repo, $this->root . '/managed', $this->root . '/release');
            self::fail('Expected unsafe archive refusal');
        } catch (InventoryError $error) {
            self::assertStringContainsString('absolute', $error->getMessage());
            self::assertSame(['.', '..'], scandir($this->root . '/release'));
        }
    }
}
