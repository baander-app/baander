<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Local contracts for the workflow tree that Forgejo and GitHub both run, with real shell checks.
 *
 * Expressions are evaluated by a small evaluator for the subset the workflows use, once with the
 * GitHub server URL and once with a Forgejo one. This does not run either forge's scheduler.
 */
final class PublicationWorkflowTest extends TestCase
{
    private const string FORGE = "github.server_url == 'https://github.com'";
    private const string TRUSTED = "github.event_name != 'pull_request' || github.event.pull_request.head.repo.full_name == github.repository";
    private const string UNLESS_CANCELLED = '${{ !cancelled() }}';
    /** A check that also runs after a failed check, but never against images the job did not receive. */
    private const string UNLESS_CANCELLED_WITH_IMAGES = "\${{ !cancelled() && steps.images.conclusion == 'success' }}";
    private const string CANCEL_PULL_REQUESTS = "\${{ github.event_name == 'pull_request' }}";
    private const string GITHUB = 'https://github.com';
    private const string FORGEJO = 'https://forge.baander.app';
    private const string REPOSITORY = 'baander-app/baander';
    private const string FORK = 'contributor/baander';
    /** The runner label a Forgejo pull request from a fork resolves to; no runner serves it. */
    private const string FORK_LABEL = 'fork-pull-request';
    private const string RUNS_ON = "\${{ github.server_url == 'https://github.com' && 'ubuntu-latest' || (github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name != github.repository) && 'fork-pull-request' || 'docker-cli' }}";
    private const string UPLOAD_ARTIFACT = 'actions/upload-artifact@cf430e030ddbb5b0abf93d22962f4752f3646cd9';
    private const string FORGEJO_UPLOAD_ARTIFACT = './.github/actions/forgejo-upload-artifact';
    private const array GATE_WORKFLOWS = ['ci.yaml', 'website.yaml', 'dsp-analysis.yaml', 'registry-nightly.yaml', 'dependency-advisories.yaml'];
    /**
     * Upstream job images used as published, by digest: the Docker CLI and the Tumbleweed release the Qt client targets.
     * Tumbleweed is named by the tag of one build: openSUSE replaces the index behind `latest` and a date within days
     * and deletes the old one, and keeps the index of a build.
     */
    private const string UPSTREAM_IMAGE = '~^(?:docker:cli|registry\.opensuse\.org/opensuse/tumbleweed:\d{8}\.\d+\.\d+)@sha256:[0-9a-f]{64}$~D';
    /** The steps a check job runs before its checks that the merge job, which runs no fixture or browser, leaves out. */
    private const array MERGE_SKIPS = ['Select mirrored drill images', 'Pull fixture images', 'Build movie player for full-stack playback'];
    private const string MIRROR_COPY = "Mirror the drills' Docker Hub images";
    private const string MIRROR_SELECTION = 'Select mirrored drill images';
    private const string HAS_DOCKERHUB = "\${{ secrets.DOCKERHUB_TOKEN != '' && (vars.DOCKERHUB_USERNAME || secrets.DOCKERHUB_USERNAME) != '' }}";
    private const string DOCKERHUB_LOGIN = 'timeout --kill-after=10 60 docker login';
    private const string MEDIA_PREFIX_ACTION = './.github/actions/qt-media-prefix';
    private const string MEDIA_PREFIX = 'ui/qt/build/qt-media';
    /** Caches whose content no hash of files names: the baselines of a few hundred bytes, and the compilers'. */
    private const string NAMED_AFTER_THE_COMMIT = '~^coverage-[a-z]+-$|compiler-cache-$~';
    private const array HEAD_OF_MASTER = ['steps' => ['head' => ['outputs' => ['current' => 'true']]]];
    /** The ci.yaml jobs that test the build job's images. */
    private const array IMAGE_CONSUMERS = [
        'backend-runtime',
        'backend-shard',
        'quality-gate',
        'static-checks',
        'tooling-regressions',
        'tooling-runner-image',
        'development-safety',
        'browser-playback',
        'worker-chromium',
        'worker-firefox',
        'worker-runtime-drills',
        'web-runtime-drills',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-publication-' . (random_bytes(8) |> bin2hex(...));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testApplicationPublicationRequiresAllQualificationJobs(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $publisher = $jobs['build-and-push'];
        self::assertSame([
            ...self::IMAGE_CONSUMERS,
            'frontend-quality',
            'reader-browsers',
            'dsp-quality',
            'registry-quality',
            'registry-container-quality',
            'registry-backup-quality',
            'registry-thread-quality',
            'registry-fuzz-quality',
            'registry-static-quality',
            'production-image',
            'production-image-arm64',
        ], $publisher['needs']);
        self::assertSame(['release', 'sanitize'], $jobs['registry-quality']['strategy']['matrix']['mode']);
        self::assertSame(
            [
                'yarn test:reading --project=chromium' => 'chromium',
                'yarn test:reading --project=firefox' => 'firefox',
                'yarn test:reading --project=webkit' => 'webkit',
                'yarn test:books --project=chromium' => 'chromium',
                'yarn test:books --project=firefox' => 'firefox',
                'yarn test:books --project=webkit' => 'webkit',
                'yarn test:browser' => 'chromium firefox webkit',
            ],
            array_column($jobs['reader-browsers']['strategy']['matrix']['include'], 'browsers', 'command'),
        );
        self::assertSame('yarn exec playwright install --with-deps ${{ matrix.browsers }}', $this->step($jobs['reader-browsers'], 'Install browser test runtime')['run']);
        self::assertSame('${{ matrix.command }}', $this->step($jobs['reader-browsers'], 'The reader in its browsers')['run']);
        self::assertArrayNotHasKey('continue-on-error', $publisher);
        self::assertArrayNotHasKey('if', $publisher);

        foreach (self::qualificationCommands() as [$job, $stepName, $command]) {
            $step = $this->step($jobs[$job], $stepName);
            self::assertStringContainsString($command, $step['run']);
            self::assertArrayNotHasKey('continue-on-error', $step);
            self::assertContains($step['if'] ?? null, [null, self::UNLESS_CANCELLED, self::UNLESS_CANCELLED_WITH_IMAGES], $stepName);
            self::assertArrayNotHasKey('continue-on-error', $jobs[$job]);
        }

        foreach ($jobs as $jobName => $job) {
            foreach ($job['steps'] as $step) {
                if (preg_match_all('~--revision\s+("[^"]*"|\S+)~', $step['run'] ?? '', $revisions) > 0) {
                    $revisionCount = count($revisions[1]);
                    // A pull request image carries the head commit it qualified, not the merge commit.
                    self::assertSame(
                        array_fill(0, $revisionCount, '"${{ github.event.pull_request.head.sha || github.sha }}"'),
                        $revisions[1],
                        $jobName . ' ' . $step['name'],
                    );
                }
            }
        }

        $producer = $jobs['production-image'];
        self::assertArrayNotHasKey('needs', $producer);
        $build = $this->step($producer, 'Build production image');
        self::assertStringContainsString('php scripts/build-application.php --buildx', $build['run']);
        self::assertStringContainsString('--target production', $build['run']);
        self::assertStringContainsString('--tag "${CI_IMAGE}-production"', $build['run']);
        self::assertStringNotContainsString('$IMAGE_NAME', $build['run'], 'Only build-and-push gives the image a registry name');
        self::assertArrayNotHasKey('if', $build);
        foreach ($jobs as $jobName => $job) {
            foreach ($job['steps'] as $step) {
                if (str_contains($step['run'] ?? '', '--target production')) {
                    self::assertStringNotContainsString('--cache-from', $step['run'], $jobName . ' ' . $step['name'] . ' builds the published image without a cache a check job can write');
                }
            }
        }

        $inventory = $this->step($producer, 'Collect and verify production packaged inventory');
        self::assertStringContainsString('scripts/collect-packaged-inventory.sh', $inventory['run']);
        self::assertStringContainsString('--image "${CI_IMAGE}-production"', $inventory['run']);
        self::assertArrayNotHasKey('if', $inventory);
        self::assertArrayNotHasKey('continue-on-error', $inventory);
        $names = array_column($producer['steps'], 'name');
        self::assertLessThan(array_search($inventory['name'], $names, true), array_search($build['name'], $names, true));
        self::assertLessThan(array_search('Pack the production image', $names, true), array_search($inventory['name'], $names, true));

        self::assertStringNotContainsString('build-application.php', Yaml::dump($publisher['steps'], 99));
        $publication = $this->step($publisher, 'Push verified production image');
        $latest = $this->step($publisher, 'Move latest to the verified production image');
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            foreach ([$publication, $latest] as $push) {
                self::assertTrue(self::runs($push, self::context($server) + self::HEAD_OF_MASTER), $server);
                self::assertFalse(self::runs($push, self::context($server, 'pull_request')), $server);
                self::assertFalse(self::runs($push, self::context($server, 'pull_request', self::FORK)), $server);
            }
        }
        self::assertStringContainsString('push "$REGISTRY/$IMAGE_NAME:${{ github.sha }}"', $publication['run']);
        self::assertStringNotContainsString(':latest', $publication['run']);
        self::assertStringContainsString('docker push "$REGISTRY/$IMAGE_NAME:latest"', $latest['run']);
        $names = array_column($publisher['steps'], 'name');
        self::assertLessThan(array_search($publication['name'], $names, true), array_search('Load the production image', $names, true));
        self::assertLessThan(array_search($latest['name'], $names, true), array_search($publication['name'], $names, true));
    }

    /**
     * A full run keys its concurrency group by run ID alone, so no push and no other full run shares it.
     * The ref cannot tell them apart: a scheduled run on GitHub has a push's ref, and Forgejo may give it
     * the ref `master`.
     */
    public function testFullRunsKeepAGroupOfTheirOwnAndPublishNoImage(): void
    {
        $workflow = $this->workflow('ci.yaml');
        self::assertSame(['push', 'pull_request', 'schedule', 'workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame([['cron' => '17 3 * * *']], $workflow['on']['schedule']);
        self::assertNull($workflow['on']['workflow_dispatch']);
        self::assertTrue($workflow['concurrency']['cancel-in-progress']);

        $run = static function (string $server, string $event, string $runId = '101', ?string $ref = null): array {
            $context = self::context($server, $event) + self::HEAD_OF_MASTER;
            $context['github']['run_id'] = $runId;
            $context['github']['ref'] = $ref ?? $context['github']['ref'];
            return $context;
        };
        $group = static fn(string $server, string $event, string $runId = '101', ?string $ref = null): mixed
            => self::interpolate($workflow['concurrency']['group'], $run($server, $event, $runId, $ref));
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            self::assertSame('ci-refs/heads/master', $group($server, 'push'), $server);
            self::assertSame('ci-refs/heads/master', $group($server, 'push', '102'), $server . ': a newer push shares the group and cancels the older run');
            self::assertSame('ci-refs/pull/7/merge', $group($server, 'pull_request'), $server);
            self::assertSame(
                ['ci-full-201', 'ci-full-202', 'ci-full-203', 'ci-full-204'],
                [
                    $group($server, 'schedule', '201'),
                    $group($server, 'schedule', '202'),
                    $group($server, 'schedule', '203', 'master'),
                    $group($server, 'workflow_dispatch', '204'),
                ],
                $server,
            );
        }

        // Each context, and whether it is a push, the only event that publishes.
        $contexts = [];
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            $contexts[$server . ' push to master'] = [$run($server, 'push'), true];
            foreach ([['schedule', 'refs/heads/master'], ['schedule', 'master'], ['workflow_dispatch', 'refs/heads/master']] as [$event, $ref]) {
                $contexts[$server . ' ' . $event . ' from ' . $ref] = [$run($server, $event, ref: $ref), false];
            }
        }
        $registrySteps = static fn(array $job): array => array_filter($job['steps'], static fn(array $step): bool => in_array(self::writeKind($step), ['login', 'publish', 'mirror'], true));
        $publication = array_column($registrySteps($workflow['jobs']['build-and-push']), 'name');
        self::assertSame(['Login to Container Registry', 'Push verified production image', 'Move latest to the verified production image'], $publication);
        foreach ($workflow['jobs'] as $jobName => $job) {
            // build-and-push logs in only to publish; every other job logs in to pull the images it tests.
            $publishes = $jobName === 'build-and-push';
            foreach ($registrySteps($job) as $step) {
                if (self::writeKind($step) === 'mirror') {
                    self::assertSame('build', $jobName, $step['name'] . ' copies images outside build');
                    foreach ($contexts as $label => [$context]) {
                        self::assertSame(str_starts_with($label, self::GITHUB), self::runs($step, self::withDockerHub($context, $job), $job), $jobName . ' ' . $step['name'] . ' on ' . $label);
                    }
                    continue;
                }
                self::assertTrue($publishes || self::writeKind($step) === 'login', $jobName . ' ' . $step['name'] . ' publishes outside build-and-push');
                foreach ($contexts as $label => [$context, $push]) {
                    self::assertSame($push || !$publishes, self::runs($step, $context, $job), $jobName . ' ' . $step['name'] . ' on ' . $label);
                }
            }
        }
    }

    public function testDspGateUsesTheExistingPinnedQualificationRecipe(): void
    {
        $application = $this->workflow('ci.yaml')['jobs']['dsp-quality'];
        $standalone = $this->workflow('dsp-analysis.yaml')['jobs']['qualify'];

        foreach (['Prepare standalone PHP tooling', 'Install pinned Emscripten', 'Build and qualify analysis modules'] as $name) {
            self::assertSame($this->step($standalone, $name)['run'], $this->step($application, $name)['run']);
        }
    }

    public function testRegistryQualificationHasDedicatedBoundedStorage(): void
    {
        $job = $this->workflow('ci.yaml')['jobs']['registry-quality'];
        self::assertSame(['release', 'sanitize'], $job['strategy']['matrix']['mode']);
        self::assertSame('/run/baander-registry-full-disk', $job['env']['REGISTRY_FULL_DISK_ROOT'] ?? null);
        self::assertSame(
            '--tmpfs /run/baander-registry-full-disk:rw,noexec,nosuid,nodev,size=128m,mode=0700',
            $job['container']['options'] ?? null,
        );
    }

    public function testRegistryContainerAndBackupJobsKeepTheirInventoriesApart(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $artifacts = [
            'registry-container-quality' => ['packaged', 'registry-packaged-inventory'],
            'registry-backup-quality' => ['backup', 'registry-backup-inventory'],
        ];
        foreach ($artifacts as $jobName => [$label, $artifact]) {
            $job = $jobs[$jobName];
            $output = $job['env']['REGISTRY_INVENTORY_OUTPUT'];
            self::assertSame('var/test-runs/registry-inventory', $output);
            // testForgejoUploadCompositeWrapsTheOnlyPinnedFullUrlAction holds the Forgejo twin to this step.
            $upload = $this->step($job, 'Preserve ' . $label . ' Registry inventories on GitHub');
            self::assertStringStartsWith('always() && ', $upload['if']);
            self::assertSame($artifact, $upload['with']['name']);
            self::assertSame($output . '/', $upload['with']['path']);
            self::assertSame('error', $upload['with']['if-no-files-found']);
        }
        self::assertNotContains('php scripts/test.php run registry-backup', array_column($jobs['registry-container-quality']['steps'], 'run'));
    }

    public function testTheRegistryBackupJobBuildsItsImagesWithoutAStoredCache(): void
    {
        $job = $this->workflow('ci.yaml')['jobs']['registry-backup-quality'];
        self::assertSame([], array_filter($job['steps'], static fn(array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache')));
        self::assertArrayNotHasKey('env', $this->step($job, 'Qualify encrypted registry backup and recovery'));
    }

    public function testNightlyRegistryRunsFiveVoterFuzzAndRetainsDiagnostics(): void
    {
        $workflow = $this->workflow('registry-nightly.yaml');
        self::assertSame(['schedule', 'workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame([['cron' => '17 2 * * *']], $workflow['on']['schedule']);
        $job = $workflow['jobs']['qualify'];
        $existing = $this->workflow('ci.yaml')['jobs']['registry-fuzz-quality'];
        self::assertSame($existing['runs-on'], $job['runs-on']);
        self::assertSame($existing['container']['image'], $job['container']['image']);
        self::assertSame('--init', $job['container']['options']);
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            self::assertSame(45, self::timeout($job, self::context($server)), $server);
        }
        self::assertSame(
            $this->step($existing, 'Install parser fuzz toolchain')['run'],
            $this->step($job, 'Install parser fuzz toolchain')['run'],
        );
        self::assertSame(
            $this->step($existing, 'Prepare standalone PHP tooling')['run'],
            $this->step($job, 'Prepare standalone PHP tooling')['run'],
        );
        $run = $this->step($job, 'Qualify five-voter Registry');
        self::assertSame('REGISTRY_SUBJECT_PYTHON=/usr/bin/python3 php scripts/test.php run registry fuzz', $run['run']);
        self::assertSame('5', $run['env']['REGISTRY_CLUSTER_NODES']);
        self::assertSame('10000', $run['env']['REGISTRY_FUZZ_RUNS']);
        self::assertSame('120', $run['env']['REGISTRY_FUZZ_SECONDS']);
        self::assertSame($this->step($existing, 'Fuzz registry parser and registration validation')['env']['CXX'], $run['env']['CXX']);
        self::assertArrayNotHasKey('continue-on-error', $run);
        self::assertArrayNotHasKey('continue-on-error', $job);
        self::assertArrayNotHasKey('if', $run);
        $output = 'var/test-runs/registry-nightly/${{ github.run_id }}-${{ github.run_attempt }}';
        self::assertSame($output, $run['env']['REGISTRY_QUALIFICATION_OUTPUT']);
        $existingUpload = $this->step($this->workflow('ci.yaml')['jobs']['registry-container-quality'], 'Preserve packaged Registry inventories on GitHub');
        foreach (['GitHub', 'Forgejo'] as $forge) {
            $upload = $this->step($job, 'Preserve nightly qualification evidence on ' . $forge);
            self::assertSame($this->step($this->workflow('ci.yaml')['jobs']['registry-container-quality'], 'Preserve packaged Registry inventories on ' . $forge)['uses'], $upload['uses']);
            self::assertStringStartsWith('always() && ', $upload['if']);
            self::assertSame($output, $upload['with']['path']);
            self::assertSame('registry-nightly-${{ github.run_id }}-${{ github.run_attempt }}', $upload['with']['name']);
            self::assertSame(14, $upload['with']['retention-days']);
            self::assertSame('error', $upload['with']['if-no-files-found']);
        }
        self::assertSame(self::UPLOAD_ARTIFACT, $existingUpload['uses']);
    }

    public function testDependencyAdvisoriesAreAuditedDailyForBothEcosystemsByOneWorkflow(): void
    {
        $root = dirname(__DIR__, 5);
        foreach (['.forgejo/workflows', '.gitea/workflows'] as $directory) {
            self::assertDirectoryDoesNotExist($root . '/' . $directory, 'Forgejo runs the first workflow directory it finds and ignores the shared tree');
        }
        $auditing = array_filter(self::documents($root), static fn(array $entry): bool => str_contains($entry['source'], '--advisories-only'));
        self::assertSame(['.github/workflows/dependency-advisories.yaml'], array_keys($auditing));

        $workflow = $this->workflow('dependency-advisories.yaml');
        self::assertSame(['schedule', 'workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame([['cron' => '41 4 * * *']], $workflow['on']['schedule']);
        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        self::assertSame(['audit'], array_keys($workflow['jobs']));
        $job = $workflow['jobs']['audit'];
        $nightly = $this->workflow('registry-nightly.yaml')['jobs']['qualify'];
        self::assertSame($nightly['runs-on'], $job['runs-on']);
        self::assertSame($nightly['container'], $job['container']);
        self::assertSame($this->step($nightly, 'Checkout'), $this->step($job, 'Checkout'));
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            self::assertSame(30, self::timeout($job, self::context($server)), $server);
        }
        foreach (['permissions', 'if', 'continue-on-error'] as $key) {
            self::assertArrayNotHasKey($key, $job);
        }
        self::assertStringContainsString(
            'composer --working-dir=scripts install',
            $this->step($job, 'Prepare standalone PHP tooling')['run'],
        );

        self::assertSame(
            ['Checkout', 'Prepare standalone PHP tooling', 'PHP lock advisories', 'JavaScript lock advisories', 'Docker Hub login', 'Image digest drift'],
            array_column($job['steps'], 'name'),
        );
        $php = $this->step($job, 'PHP lock advisories');
        $javascript = $this->step($job, 'JavaScript lock advisories');
        $login = $this->step($job, 'Docker Hub login');
        $drift = $this->step($job, 'Image digest drift');
        // The whole command: nothing after it can replace the checker's exit status.
        self::assertSame('php scripts/check-php-dependencies.php --advisories-only', $php['run']);
        self::assertSame('php scripts/check-js-dependencies.php --advisories-only', $javascript['run']);
        self::assertSame('php scripts/check-php-dependencies.php --image-drift', $drift['run']);
        self::assertArrayNotHasKey('if', $php);
        // An open finding in one report must not keep the next one from running.
        self::assertSame('always()', $javascript['if']);
        self::assertSame('always()', $drift['if']);
        foreach ([$php, $javascript, $login, $drift] as $step) {
            self::assertArrayNotHasKey('continue-on-error', $step);
        }

        // A step condition cannot read secrets, so the job states whether a token and a username are set.
        self::assertSame("always() && env.HAS_DOCKERHUB == 'true'", $login['if']);
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            // A forge answers an unset secret or variable with the empty string.
            foreach ([
                'token and username variable' => ['dockerhub-token', 'baander', '', true],
                'token and username secret' => ['dockerhub-token', '', 'baander', true],
                'token without a username' => ['dockerhub-token', '', '', false],
                'username without a token' => ['', 'baander', '', false],
                'neither' => ['', '', '', false],
            ] as $case => [$token, $variable, $secret, $logsIn]) {
                $context = self::context($server);
                $context['secrets']['DOCKERHUB_TOKEN'] = $token;
                $context['secrets']['DOCKERHUB_USERNAME'] = $secret;
                $context['vars']['DOCKERHUB_USERNAME'] = $variable;
                $context['env'] = array_map(static fn(mixed $value): string => self::text(self::interpolate($value, $context)), $job['env']);
                self::assertSame($logsIn, self::runs($login, $context, $job), $server . ': ' . $case);
                if ($logsIn) {
                    self::assertSame('baander', self::text(self::interpolate($login['env']['DOCKERHUB_USERNAME'], $context)), $server . ': ' . $case);
                }
            }
        }
        self::assertSame(['DOCKERHUB_USERNAME' => '${{ vars.DOCKERHUB_USERNAME || secrets.DOCKERHUB_USERNAME }}', 'DOCKERHUB_TOKEN' => '${{ secrets.DOCKERHUB_TOKEN }}'], $login['env']);
        self::assertSame('printf \'%s\n\' "$DOCKERHUB_TOKEN" | docker login -u "$DOCKERHUB_USERNAME" --password-stdin', $login['run']);
    }

    #[DataProvider('requiredRegistryModeProvider')]
    public function testRegistryQualificationRejectsMissingStorageBeforeDownloading(string $mode): void
    {
        $process = $this->registryRecipe($mode, false);
        $process->run();

        self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('REGISTRY_FULL_DISK_ROOT', $process->getErrorOutput());
        self::assertStringNotContainsString('curl ', $this->registryCalls());
        self::assertStringNotContainsString('run_storage_contract.php', $this->registryCalls());
    }

    #[DataProvider('requiredRegistryModeProvider')]
    public function testRegistryQualificationRejectsUnsafeStorageBeforeDownloading(string $mode): void
    {
        $process = $this->registryRecipe($mode, true, 43);
        $process->run();

        self::assertSame(43, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('validateRoot', $this->registryCalls());
        self::assertStringNotContainsString('curl ', $this->registryCalls());
        self::assertStringNotContainsString('run_storage_contract.php', $this->registryCalls());
    }

    #[DataProvider('requiredRegistryModeProvider')]
    public function testRegistryStorageFailureStopsTheActualQualificationRecipe(string $mode): void
    {
        $process = $this->registryRecipe($mode, true);
        $process->run();

        self::assertSame(47, $process->getExitCode(), $process->getErrorOutput());
        $calls = $this->registryCalls();
        self::assertStringContainsString('validateRoot', $calls);
        self::assertStringContainsString('test_storage_cleanup.php', $calls);
        self::assertStringContainsString('run_storage_contract.php', $calls);
        self::assertStringContainsString('--storage-root /run/baander-registry-full-disk', $calls);
        self::assertStringContainsString('--rqlited ', $calls);
        self::assertStringContainsString('--server ', $calls);
        self::assertStringContainsString('run_restore_contract.php', $calls);
        self::assertLessThan(strpos($calls, 'curl '), strpos($calls, 'validateRoot'));
        self::assertLessThan(strpos($calls, 'run_storage_contract.php'), strpos($calls, 'run_restore_contract.php'));
        self::assertStringNotContainsString('run_load_smoke.php', $calls);
        self::assertStringNotContainsString('qualification passed', $process->getOutput());
    }

    #[DataProvider('registryModeProvider')]
    public function testRegistryStorageHelperFailureStopsEveryQualificationMode(string $mode): void
    {
        $process = $this->registryRecipe($mode, in_array($mode, ['release', 'sanitize'], true), storageHelperExit: 49);
        $process->run();

        self::assertSame(49, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('test_storage_cleanup.php', $this->registryCalls());
        self::assertStringNotContainsString('run_storage_contract.php', $this->registryCalls());
        self::assertStringNotContainsString('qualification passed', $process->getOutput());
    }

    /** @return iterable<string, array{string}> */
    public static function requiredRegistryModeProvider(): iterable
    {
        yield 'release' => ['release'];
        yield 'sanitize' => ['sanitize'];
    }

    /** @return iterable<string, array{string}> */
    public static function registryModeProvider(): iterable
    {
        yield from self::requiredRegistryModeProvider();
        yield 'thread' => ['thread'];
        yield 'fuzz' => ['fuzz'];
    }

    #[DataProvider('failedQualificationProvider')]
    public function testFailedQualificationShellPropagatesFailureThroughRequiredDependency(
        string $server,
        string $job,
        string $stepName,
        string $command,
        string $matrixMode = 'release',
    ): void {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $step = $this->step($jobs[$job], $stepName);
        $tools = $this->directory . '/tools';
        new Filesystem()->mkdir([$tools, $this->directory . '/scripts', $this->directory . '/sdk']);
        file_put_contents($this->directory . '/sdk/emsdk_env.sh', '');
        $log = $this->directory . '/calls';
        foreach (['yarn', 'corepack', 'docker', 'node', 'bash', 'php'] as $tool) {
            $script = <<<'SH'
#!/bin/sh
printf '%s %s\n' "$(basename "$0")" "$*" >> "$CALL_LOG"
case "$(basename "$0") $*" in
  *"$FAIL_COMMAND"*) exit 47 ;;
esac
exit 0
SH;
            file_put_contents($tools . '/' . $tool, $script);
            chmod($tools . '/' . $tool, 0755);
        }
        $shell = str_replace('/tmp/baander-dsp-emsdk', $this->directory . '/sdk', $step['run'])
            |> (static fn(string $run): string => self::interpolate($run, self::context($server, matrix: ['mode' => $matrixMode])));
        self::assertStringNotContainsString('${{', $shell);
        $process = new Process(['/bin/bash', '-eo', 'pipefail', '-c', $shell], $this->directory, [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $log,
            'FAIL_COMMAND' => $command,
            'CI_IMAGE' => 'test-image',
            'CI_TEST_CONTAINER' => 'test-container',
            'CI_NETWORK' => 'test-network',
            'GITHUB_SERVER_URL' => $server,
        ]);
        $process->run();
        self::assertSame(47, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString($command, file_get_contents($log));
        self::assertContains($job, $jobs['build-and-push']['needs']);
        if ($stepName === 'Web checks') {
            self::assertStringNotContainsString('yarn build', file_get_contents($log));
        }
    }

    public function testAllWorkflowCheckoutsStayOnEventCommitAfterBranchAdvances(): void
    {
        $remote = $this->directory . '/origin.git';
        $writer = $this->directory . '/writer';
        $this->git(['init', '--bare', $remote]);
        $this->git(['init', '-b', 'master', $writer]);
        $this->git(['config', 'user.name', 'Workflow Test'], $writer);
        $this->git(['config', 'user.email', 'workflow@baander.app'], $writer);
        file_put_contents($writer . '/version', 'qualified');
        $this->git(['add', 'version'], $writer);
        $this->git(['commit', '-m', 'qualified event'], $writer);
        $sha = trim($this->git(['rev-parse', 'HEAD'], $writer));
        $this->git(['remote', 'add', 'origin', $remote], $writer);
        $this->git(['push', 'origin', 'master'], $writer);
        file_put_contents($writer . '/version', 'unqualified branch tip');
        $this->git(['commit', '-am', 'advance branch'], $writer);
        $this->git(['push', 'origin', 'master'], $writer);
        $advancedSha = trim($this->git(['rev-parse', 'HEAD'], $writer));

        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            foreach (self::GATE_WORKFLOWS as $file) {
                foreach ($this->workflow($file)['jobs'] as $jobName => $job) {
                    $checkout = $this->step($job, 'Checkout')['run'];
                    self::assertStringNotContainsString('github.ref', $checkout);
                    self::assertStringContainsString('git rev-parse HEAD', $checkout);
                    $workspace = $this->directory . '/' . parse_url($server, PHP_URL_HOST) . '-' . $file . '-' . $jobName;
                    new Filesystem()->mkdir($workspace);
                    $this->checkout($checkout, $remote, $sha, $server, $workspace)->mustRun();
                    self::assertSame($sha, trim($this->git(['rev-parse', 'HEAD'], $workspace)));
                    self::assertSame('qualified', file_get_contents($workspace . '/version'));
                }
            }
        }

        // Deliberately select the newer commit: the actual HEAD assertion must reject it.
        $checkout = $this->step($this->workflow('ci.yaml')['jobs']['build-and-push'], 'Checkout')['run'];
        $script = self::interpolate($checkout, self::checkoutContext($remote, $sha, self::GITHUB));
        $script = str_replace(
            'git checkout -q --detach "' . $sha . '"',
            'git fetch -q origin "' . $advancedSha . '"' . "\n"
                . 'git checkout -q --detach "' . $advancedSha . '"',
            $script,
        );
        $workspace = $this->directory . '/mismatched-head';
        new Filesystem()->mkdir($workspace);
        $process = new Process(['/bin/bash', '-e', '-c', $script], $workspace, ['GIT_TOKEN' => 'local-test-token', 'GITHUB_SERVER_URL' => self::GITHUB]);
        $process->run();
        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame($advancedSha, trim($this->git(['rev-parse', 'HEAD'], $workspace)));
    }

    public function testPullRequestCheckoutQualifiesTheHeadCommitInsteadOfTheMergeCommit(): void
    {
        $remote = $this->directory . '/origin.git';
        $writer = $this->directory . '/writer';
        $this->git(['init', '--bare', $remote]);
        $this->git(['init', '-b', 'master', $writer]);
        $this->git(['config', 'user.name', 'Workflow Test'], $writer);
        $this->git(['config', 'user.email', 'workflow@baander.app'], $writer);
        file_put_contents($writer . '/version', 'pull request head');
        $this->git(['add', 'version'], $writer);
        $this->git(['commit', '-m', 'pull request head'], $writer);
        $head = trim($this->git(['rev-parse', 'HEAD'], $writer));
        $this->git(['remote', 'add', 'origin', $remote], $writer);
        $this->git(['push', 'origin', 'master:refs/heads/feature'], $writer);
        file_put_contents($writer . '/version', 'merge preview');
        $this->git(['commit', '-am', 'merge preview'], $writer);
        $merge = trim($this->git(['rev-parse', 'HEAD'], $writer));
        $this->git(['push', 'origin', 'master'], $writer);

        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            $checkout = $this->step($this->workflow('ci.yaml')['jobs']['quality-gate'], 'Checkout')['run'];
            $workspace = $this->directory . '/pull-request-' . parse_url($server, PHP_URL_HOST);
            new Filesystem()->mkdir($workspace);
            $this->checkout($checkout, $remote, $head, $server, $workspace, $merge)->mustRun();
            self::assertSame($head, trim($this->git(['rev-parse', 'HEAD'], $workspace)));
            self::assertSame('pull request head', file_get_contents($workspace . '/version'));
        }
    }

    public function testUnavailableEventCommitFailsCheckoutInsteadOfUsingBranchTip(): void
    {
        $remote = $this->directory . '/empty.git';
        $this->git(['init', '--bare', $remote]);
        $checkout = $this->step($this->workflow('ci.yaml')['jobs']['build-and-push'], 'Checkout')['run'];
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            $workspace = $this->directory . '/checkout-' . parse_url($server, PHP_URL_HOST);
            new Filesystem()->mkdir($workspace);
            $process = $this->checkout($checkout, $remote, str_repeat('a', 40), $server, $workspace);
            $process->run();
            self::assertFalse($process->isSuccessful());
        }
    }

    public function testSharedTreeReplacesTheForgejoWorkflowDirectory(): void
    {
        $root = dirname(__DIR__, 5);
        self::assertDirectoryDoesNotExist($root . '/.forgejo/workflows');
        foreach ([...self::GATE_WORKFLOWS, 'runner.yaml', 'postgres.yaml', 'nginx.yaml', 'ffmpeg.yaml', 'audio-core.yml'] as $file) {
            self::assertFileExists($root . '/.github/workflows/' . $file);
        }
        $documents = self::documents($root);
        self::assertSame([], self::treeViolations($documents), implode("\n", self::treeViolations($documents)));
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('treeViolationProvider')]
    public function testTreeContractRejectsEachForbiddenShape(string $path, callable $mutate, string $expected): void
    {
        $valid = self::syntheticWorkflow();
        self::assertSame([], self::treeViolations(['.github/workflows/synthetic.yaml' => ['source' => Yaml::dump($valid, 8), 'document' => $valid]]));
        $document = $mutate($path === '.github/workflows/synthetic.yaml' ? $valid : ['runs' => ['using' => 'composite', 'steps' => []]]);
        $violations = self::treeViolations([$path => ['source' => Yaml::dump($document, 8), 'document' => $document]]);
        self::assertNotSame([], array_filter($violations, static fn(string $line): bool => str_contains($line, $expected)), implode("\n", $violations));
    }

    /** @return iterable<string, array{string, callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function treeViolationProvider(): iterable
    {
        $workflow = '.github/workflows/synthetic.yaml';
        $step = static fn(array $step): callable => static function (array $document) use ($step): array {
            $document['jobs']['gate']['steps'][] = $step;
            return $document;
        };
        yield 'full-URL uses in a workflow' => [$workflow, $step(['uses' => 'https://code.forgejo.org/forgejo/upload-artifact@' . str_repeat('a', 40)]), 'full-URL'];
        yield 'full-URL uses in a shared action' => ['.github/actions/shared/action.yml', static function (array $document): array {
            $document['runs']['steps'][] = ['uses' => 'https://code.forgejo.org/forgejo/upload-artifact@' . str_repeat('a', 40)];
            return $document;
        }, 'full-URL'];
        yield 'Forgejo action outside its composite' => ['.github/actions/shared/action.yml', static function (array $document): array {
            $document['runs']['steps'][] = ['uses' => 'https://code.forgejo.org/forgejo/upload-artifact@v4'];
            return $document;
        }, 'not pinned'];
        yield 'cache save of a shared action without trusted-run guard' => ['.github/actions/shared/action.yml', static function (array $document): array {
            $document['runs']['steps'][] = ['name' => 'Save', 'if' => "github.ref == 'refs/heads/master'", 'uses' => 'actions/cache/save@' . str_repeat('a', 40)];
            return $document;
        }, 'trusted-run'];
        yield 'unpinned action' => [$workflow, $step(['uses' => 'actions/cache/save@v4']), 'not pinned'];
        yield 'Forgejo context expression' => [$workflow, $step(['name' => 'Revision', 'run' => 'echo "${{ forgejo.sha }}"']), 'Forgejo-only'];
        yield 'Forgejo server version' => [$workflow, $step(['name' => 'Version', 'if' => 'github.forgejo_server_version', 'run' => 'true']), 'Forgejo-only'];
        yield 'write step without trusted-run guard' => [$workflow, $step(['name' => 'Save', 'if' => "github.ref == 'refs/heads/master'", 'uses' => 'actions/cache/save@' . str_repeat('a', 40)]), 'trusted-run'];
        yield 'login reachable from a fork' => [$workflow, $step(['name' => 'Login', 'run' => 'docker login registry.baander.app']), 'trusted-run'];
        yield 'host mount without forge guard' => [$workflow, $step(['name' => 'Clean', 'run' => 'docker run --rm -v /opt/ghc:/cleanup/ghc alpine true']), 'host paths'];
        yield 'checkout without safe directory' => [$workflow, $step(['name' => 'Checkout', 'run' => "git init -q\ngit fetch -q origin main"]), 'safe directory'];
        yield 'Playwright in a container without root home' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['container'] = ['image' => 'ghcr.io/baander-app/baander-runner:' . str_repeat('a', 40)];
            $document['jobs']['gate']['steps'][] = ['name' => 'Browsers', 'run' => 'yarn exec playwright install --with-deps firefox'];
            return $document;
        }, 'HOME'];
        yield 'Emscripten environment under sh' => [$workflow, $step(['name' => 'Build', 'run' => ". /tmp/emsdk/emsdk_env.sh\nemcc --version"]), 'under bash'];
        yield 'missing concurrency' => [$workflow, static function (array $document): array {
            unset($document['concurrency']);
            return $document;
        }, 'concurrency'];
        yield 'missing permissions' => [$workflow, static function (array $document): array {
            unset($document['permissions']);
            return $document;
        }, 'permissions'];
        yield 'packages write without publishing' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['permissions'] = ['contents' => 'read', 'packages' => 'write'];
            return $document;
        }, 'packages: write'];
        yield 'package store write without packages write' => [$workflow, $step([
            'name' => 'Save cache',
            'if' => "github.ref == 'refs/heads/master' && (" . self::TRUSTED . ')',
            'run' => 'php scripts/ci-package-store.php save "$CACHE_PACKAGE" cache.tar.zst /tmp/cache',
        ]), 'packages: write'];
        yield 'comment without pull-requests write' => [$workflow, $step([
            'name' => 'Comment',
            'if' => "github.event_name == 'pull_request' && (" . self::TRUSTED . ')',
            'run' => 'curl -X POST "$GITHUB_API_URL/repos/$GITHUB_REPOSITORY/issues/7/comments"',
        ]), 'pull-requests: write'];
        yield 'self-hosted label on GitHub' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['runs-on'] = 'docker-cli';
            return $document;
        }, 'runs-on'];
        yield 'fork pull request on the socket runner' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['runs-on'] = "\${{ github.server_url == 'https://github.com' && 'ubuntu-latest' || 'docker-cli' }}";
            return $document;
        }, 'runs-on'];
        yield 'runner label from a repository variable' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['runs-on'] = "\${{ github.server_url == 'https://github.com' && 'ubuntu-latest' || vars.RUNNER_LABEL }}";
            return $document;
        }, 'runs-on'];
        yield 'job container by mutable tag' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['container'] = ['image' => 'ghcr.io/baander-app/baander-runner:latest'];
            return $document;
        }, 'job container'];
        yield 'job container by floating upstream tag' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['container'] = 'docker:cli';
            return $document;
        }, 'job container'];
        yield 'unresolved timeout' => [$workflow, static function (array $document): array {
            $document['jobs']['gate']['timeout-minutes'] = '${{ vars.CI_TIMEOUT }}';
            return $document;
        }, 'timeout-minutes'];
    }

    public function testForgejoUploadCompositeWrapsTheOnlyPinnedFullUrlAction(): void
    {
        $root = dirname(__DIR__, 5);
        $path = '.github/actions/forgejo-upload-artifact/action.yml';
        $action = Yaml::parseFile($root . '/' . $path);
        self::assertSame([], self::treeViolations([$path => ['source' => (string) file_get_contents($root . '/' . $path), 'document' => $action]]));
        self::assertSame('composite', $action['runs']['using']);
        self::assertCount(1, $action['runs']['steps']);
        self::assertMatchesRegularExpression('~^https://code\.forgejo\.org/forgejo/upload-artifact@[0-9a-f]{40}$~', $action['runs']['steps'][0]['uses']);
        foreach (array_keys($action['inputs']) as $input) {
            self::assertSame('${{ inputs.' . $input . ' }}', $action['runs']['steps'][0]['with'][$input]);
        }

        $pairs = 0;
        foreach (self::GATE_WORKFLOWS as $file) {
            foreach ($this->workflow($file)['jobs'] as $jobName => $job) {
                foreach ($job['steps'] as $step) {
                    // The image handoffs have their own contract: one unzipped file kept for a day.
                    if (!str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@') || in_array($step['name'], ['Upload the CI images on GitHub', 'Upload the production image on GitHub', 'Upload the production arm64 images on GitHub'], true)) {
                        continue;
                    }
                    ++$pairs;
                    $where = $file . ' ' . $jobName . ' ' . $step['name'];
                    self::assertSame(self::UPLOAD_ARTIFACT, $step['uses'], $where);
                    self::assertStringEndsWith(' on GitHub', $step['name'], $where);
                    $twin = $this->step($job, substr($step['name'], 0, -strlen('GitHub')) . 'Forgejo');
                    self::assertSame(self::FORGEJO_UPLOAD_ARTIFACT, $twin['uses'], $where);
                    self::assertSame($step['with'], $twin['with'], $where);
                    self::assertSame(str_starts_with($step['name'], 'Hand the ') ? 1 : 14, $step['with']['retention-days'], $where);
                    self::assertSame([], array_diff(array_keys($twin['with']), array_keys($action['inputs'])), $where);
                    self::assertSame(str_replace(self::FORGE, "github.server_url != 'https://github.com'", $step['if']), $twin['if'], $where);
                    self::assertTrue(self::runs($step, self::context(self::GITHUB)), $where);
                    self::assertFalse(self::runs($step, self::context(self::FORGEJO)), $where);
                    self::assertTrue(self::runs($twin, self::context(self::FORGEJO)), $where);
                    self::assertFalse(self::runs($twin, self::context(self::GITHUB)), $where);
                }
            }
        }
        self::assertSame(24, $pairs);
        self::assertContains('.github/actions/**', $this->workflow('website.yaml')['on']['pull_request']['paths']);
    }

    #[DataProvider('publishedImageProvider')]
    public function testImagesResolveToEachForgesRegistry(string $file, string $name): void
    {
        $workflow = $this->workflow($file);
        $github = self::context(self::GITHUB);
        $forgejo = self::context(self::FORGEJO);
        self::assertSame('ghcr.io', self::interpolate($workflow['env']['REGISTRY'], $github));
        self::assertSame('baander-app/' . $name, self::interpolate($workflow['env']['IMAGE_NAME'], $github));
        self::assertSame('registry.baander.app', self::interpolate($workflow['env']['REGISTRY'], $forgejo));
        self::assertSame('baander/' . $name, self::interpolate($workflow['env']['IMAGE_NAME'], $forgejo));
        foreach ($workflow['jobs'] as $job) {
            $image = $job['container']['image'] ?? null;
            if ($image === null || preg_match(self::UPSTREAM_IMAGE, $image) === 1) {
                continue;
            }
            self::assertMatchesRegularExpression('~^ghcr\.io/baander-app/baander-runner:[0-9a-f]{40}$~', self::interpolate($image, $github));
            self::assertSame(str_replace('ghcr.io/baander-app/', 'registry.baander.app/baander/', self::interpolate($image, $github)), self::interpolate($image, $forgejo));
        }
    }

    public function testWorkflowsNameTheRunnerAndTheForgejoFfmpegCopyByCommitTag(): void
    {
        $runner = [];
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['source' => $source]) {
            preg_match_all('~baander-runner:([^\s"\'}]+)~', $source, $matches);
            foreach ($matches[1] as $tag) {
                $runner[$tag][] = $path;
            }
        }
        self::assertCount(1, $runner, 'Every job names the runner image published from one commit: ' . json_encode($runner, JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('~^[0-9a-f]{40}$~', array_key_first($runner));
        self::assertMatchesRegularExpression(
            '~^registry\.baander\.app/baander/ffmpeg-baander-static:[0-9a-f]{40}$~',
            self::interpolate($this->workflow('ci.yaml')['env']['BAANDER_FFMPEG_IMAGE'], self::context(self::FORGEJO)),
        );
        self::assertSame('', self::interpolate($this->workflow('ci.yaml')['env']['BAANDER_FFMPEG_IMAGE'], self::context(self::GITHUB)));
        self::assertStringContainsString('${{ github.sha }}', $this->step($this->workflow('runner.yaml')['jobs']['build'], 'Build runner image')['run'], 'runner.yaml tags each image with its commit');
    }

    /** @return iterable<string, array{string, string}> */
    public static function publishedImageProvider(): iterable
    {
        yield 'application' => ['ci.yaml', 'baander'];
        yield 'runner' => ['runner.yaml', 'baander-runner'];
        yield 'PostgreSQL' => ['postgres.yaml', 'baander-postgres'];
        yield 'Nginx' => ['nginx.yaml', 'baander-nginx'];
        yield 'FFmpeg' => ['ffmpeg.yaml', 'ffmpeg-baander-static'];
    }

    public function testCiPullsThePostgresImageFromEachForgesRegistry(): void
    {
        $workflow = $this->workflow('ci.yaml');
        self::assertSame('baander-app/baander-postgres', self::interpolate($workflow['env']['POSTGRES_IMAGE'], self::context(self::GITHUB)));
        self::assertSame('baander/baander-postgres', self::interpolate($workflow['env']['POSTGRES_IMAGE'], self::context(self::FORGEJO)));
        $resolve = $this->step($workflow['jobs']['build'], 'Resolve PostgreSQL image')['run'];
        self::assertStringContainsString('docker pull "$REGISTRY/$POSTGRES_IMAGE:$tag"', $resolve);
        self::assertStringContainsString('"$REGISTRY/$POSTGRES_IMAGE@sha256:"', $resolve);
        $gate = $workflow['jobs']['quality-gate'];
        self::assertSame('${{ needs.build.outputs.postgres-image }}', $gate['env']['POSTGRES_REFERENCE']);
        self::assertSame('docker pull "$POSTGRES_REFERENCE"', $this->step($gate, 'Pull PostgreSQL image')['run']);
        self::assertStringNotContainsString('$POSTGRES_IMAGE', Yaml::dump($gate, 99));
    }

    /** @return iterable<string, array{string, bool, string}> the changed file, whether the run names the commit before the push, and the tag it pulls */
    public static function databaseImagePushes(): iterable
    {
        yield 'a push that changes the image waits for its own' => ['docker/postgres/pooler/pgbouncer.ini', true, 'commit'];
        yield 'any other push' => ['src/Kernel.php', true, 'latest'];
        yield 'a run that is no push' => ['docker/postgres/pooler/pgbouncer.ini', false, 'latest'];
    }

    #[DataProvider('databaseImagePushes')]
    public function testCiTestsAPushThatChangesTheDatabaseImageAgainstThatImage(string $changed, bool $push, string $expected): void
    {
        $root = sys_get_temp_dir() . '/baander-postgres-resolution-' . bin2hex(random_bytes(6));
        $script = $this->step($this->workflow('ci.yaml')['jobs']['build'], 'Resolve PostgreSQL image')['run'];
        $filesystem = new Filesystem();
        try {
            // The first pull of the commit's tag fails, as before the image is published.
            $filesystem->dumpFile($root . '/bin/docker', <<<'SH'
                #!/bin/sh
                if [ "$1" = pull ]; then
                    echo "$2" >> "$PULLS"
                    case "$2" in *:latest) exit 0 ;; esac
                    [ "$(wc -l < "$PULLS")" -gt 1 ]
                    exit
                fi
                echo 'registry.baander.app/baander-postgres@sha256:0123'
                SH);
            $filesystem->dumpFile($root . '/bin/sleep', "#!/bin/sh\n");
            $filesystem->chmod([$root . '/bin/docker', $root . '/bin/sleep'], 0755);
            $git = static fn (string ...$arguments): string => trim((new Process(['git', '-c', 'user.name=ci', '-c', 'user.email=ci@baander.app', ...$arguments], $root . '/checkout'))->mustRun()->getOutput());
            $filesystem->mkdir($root . '/checkout');
            $git('init', '-q');
            $git('commit', '-q', '--allow-empty', '-m', 'before');
            $before = $git('rev-parse', 'HEAD');
            $filesystem->dumpFile($root . '/checkout/' . $changed, 'changed');
            $git('add', '.');
            $git('commit', '-q', '-m', 'after');

            (new Process(['sh', '-e', '-c', $script], $root . '/checkout', [
                'PATH' => $root . '/bin:' . getenv('PATH'), 'PULLS' => $root . '/pulls', 'GITHUB_OUTPUT' => $root . '/output',
                'REGISTRY' => 'registry.baander.app', 'POSTGRES_IMAGE' => 'baander-postgres', 'PUSHED_FROM' => $push ? $before : '',
            ]))->mustRun();

            $tag = $expected === 'commit' ? $git('rev-parse', 'HEAD') : $expected;
            $pulls = file($root . '/pulls', FILE_IGNORE_NEW_LINES);
            self::assertSame(array_fill(0, $expected === 'commit' ? 2 : 1, 'registry.baander.app/baander-postgres:' . $tag), $pulls);
            self::assertStringEqualsFile($root . '/output', "reference=registry.baander.app/baander-postgres@sha256:0123\n");
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testCiPullsTheExternalFixtureImagesBeforeTheFixtureLanes(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        foreach (array_diff(self::IMAGE_CONSUMERS, ['quality-gate']) as $jobName) {
            $names = array_column($jobs[$jobName]['steps'], 'name');
            $pull = array_search('Pull fixture images', $names, true);
            self::assertIsInt($pull, 'The fixture lanes resolve their images without pulling, so a fresh runner needs them pulled first');
            self::assertGreaterThan(array_search('Prepare standalone PHP tooling', $names, true), $pull, $jobName);
            self::assertLessThan(array_search('Confirm the CI images', $names, true), $pull, $jobName);
            self::assertSame(self::MIRROR_SELECTION, $names[$pull - 1], $jobName . ' selects the mirrored images right before it pulls');
        }
        $run = $this->step($jobs['worker-chromium'], 'Pull fixture images')['run'];
        self::assertStringContainsString('docker pull', $run);
        self::assertStringContainsString('images->role($argv[1])->reference', $run);
        foreach (['fixtureRedis', 'mailpit'] as $role) {
            self::assertStringContainsString($role, $run);
        }
    }

    public function testTheBuildJobCopiesTheDrillImagesWithADockerHubLoginOnlyItsStepHolds(): void
    {
        $workflow = $this->workflow('ci.yaml');
        $build = $workflow['jobs']['build'];
        self::assertSame(self::HAS_DOCKERHUB, $build['env']['HAS_DOCKERHUB'] ?? null);
        self::assertSame($this->workflow('dependency-advisories.yaml')['jobs']['audit']['env']['HAS_DOCKERHUB'], $build['env']['HAS_DOCKERHUB']);
        $copy = $this->step($build, self::MIRROR_COPY);
        self::assertSame('mirror', self::writeKind($copy));
        self::assertArrayNotHasKey('continue-on-error', $copy);
        $names = array_column($build['steps'], 'name');
        self::assertGreaterThan(array_search('Login to Container Registry', $names, true), array_search(self::MIRROR_COPY, $names, true));
        self::assertGreaterThan(array_search('Prepare standalone PHP tooling', $names, true), array_search(self::MIRROR_COPY, $names, true));
        self::assertSame(['DOCKERHUB_USERNAME' => '${{ vars.DOCKERHUB_USERNAME || secrets.DOCKERHUB_USERNAME }}', 'DOCKERHUB_TOKEN' => '${{ secrets.DOCKERHUB_TOKEN }}'], $copy['env']);
        // The job's HAS_DOCKERHUB reads only whether the token is set; outside it, only the copy step names the token.
        /** @param array<array-key, mixed> $section */
        $outsideTheTokenTest = static function (array $section, string $nested): string {
            unset($section[$nested]);
            if (($section['env']['HAS_DOCKERHUB'] ?? null) === self::HAS_DOCKERHUB) {
                unset($section['env']['HAS_DOCKERHUB']);
            }
            return Yaml::dump($section, 99);
        };
        self::assertStringNotContainsString('DOCKERHUB_TOKEN', $outsideTheTokenTest($workflow, 'jobs'), 'The workflow names the Docker Hub token outside its jobs');
        foreach ($workflow['jobs'] as $jobName => $job) {
            self::assertStringNotContainsString('DOCKERHUB_TOKEN', $outsideTheTokenTest($job, 'steps'), $jobName . ' names the Docker Hub token outside its steps');
            foreach ($job['steps'] as $step) {
                if ($step !== $copy) {
                    self::assertStringNotContainsString('DOCKERHUB_TOKEN', Yaml::dump($step, 99), $jobName . ' ' . ($step['name'] ?? 'step') . ' names the Docker Hub token');
                }
            }
        }
        foreach ([
            'push' => [self::context(self::GITHUB), true],
            'pull request from a branch' => [self::context(self::GITHUB, 'pull_request'), true],
            'pull request from a fork' => [self::context(self::GITHUB, 'pull_request', self::FORK), false],
            'full run' => [self::context(self::GITHUB, 'schedule'), true],
            'Forgejo push' => [self::context(self::FORGEJO), false],
            'Forgejo pull request' => [self::context(self::FORGEJO, 'pull_request'), false],
        ] as $case => [$context, $copies]) {
            self::assertSame($copies, self::runs($copy, self::withDockerHub($context, $build), $build), $case);
            self::assertFalse(self::runs($copy, self::withDockerHub($context, $build, ''), $build), $case . ' without a token');
        }

        $tools = $this->directory . '/tools-mirror';
        $home = $this->directory . '/mirror-home';
        new Filesystem()->mkdir([$tools, $home . '/.docker']);
        $registryLogin = '{"auths":{"ghcr.io":{"auth":"registry"}}}';
        file_put_contents($home . '/.docker/config.json', $registryLogin);
        file_put_contents($tools . '/docker', <<<'SH'
            #!/bin/sh
            echo "docker $* $DOCKER_CONFIG" >> "$CALL_LOG"
            [ -z "$LOGIN_STALLS" ] || exec sleep 30
            [ "$1" = login ] && [ "$(cat)" = dockerhub-token ] && [ -z "$LOGIN_REFUSED" ] || exit 1
            echo '{"auths":{"ghcr.io":{"auth":"registry"},"docker.io":{"auth":"dockerhub"}}}' > "$DOCKER_CONFIG/config.json"
            SH);
        file_put_contents($tools . '/php', "#!/bin/sh\necho \"php \$* \$DOCKER_CONFIG \$(cat \"\$DOCKER_CONFIG/config.json\")\" >> \"\$CALL_LOG\"\n");
        chmod($tools . '/docker', 0755);
        chmod($tools . '/php', 0755);
        $github = self::context(self::GITHUB);
        self::assertStringContainsString(self::DOCKERHUB_LOGIN, $copy['run'], 'A login that stalls ends, so the step warns instead of holding the job');
        foreach (['copied' => ['', ''], 'refused' => ['1', ''], 'stalled' => ['', '1']] as $case => [$refused, $stalls]) {
            $copied = $case === 'copied';
            $log = $this->directory . '/mirror-calls-' . $case;
            $run = self::interpolate($copy['run'], $github);
            if ($stalls !== '') {
                // A one-second limit keeps the stalled case short.
                $run = str_replace(self::DOCKERHUB_LOGIN, 'timeout --kill-after=1 1 docker login', $run);
            }
            $process = new Process(['/bin/sh', '-e', '-c', $run], $this->directory, [
                'PATH' => $tools . ':' . getenv('PATH'),
                'HOME' => $home,
                'DOCKER_CONFIG' => false,
                'CALL_LOG' => $log,
                'LOGIN_REFUSED' => $refused,
                'LOGIN_STALLS' => $stalls,
                'DOCKERHUB_USERNAME' => 'baander',
                'DOCKERHUB_TOKEN' => 'dockerhub-token',
                'REGISTRY' => self::interpolate($workflow['env']['REGISTRY'], $github),
                'IMAGE_NAME' => self::interpolate($workflow['env']['IMAGE_NAME'], $github),
            ]);
            $process->mustRun();
            $calls = file($log, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($calls);
            self::assertMatchesRegularExpression('~^docker login -u baander --password-stdin (/\S+)$~', $calls[0]);
            $configuration = substr($calls[0], strrpos($calls[0], ' ') + 1);
            self::assertNotSame($home . '/.docker', $configuration);
            self::assertDirectoryDoesNotExist($configuration, 'The step removes the configuration that holds the Docker Hub login');
            self::assertSame($registryLogin, file_get_contents($home . '/.docker/config.json'), "The job's own configuration never receives the Docker Hub login");
            if ($copied) {
                self::assertSame(
                    'php scripts/ci-image-mirror.php copy ghcr.io/baander-app ' . $configuration . ' {"auths":{"ghcr.io":{"auth":"registry"},"docker.io":{"auth":"dockerhub"}}}',
                    $calls[1] ?? null,
                );
                self::assertCount(2, $calls);
            } else {
                self::assertCount(1, $calls, 'A refused or stalled login copies nothing: ' . $case);
                self::assertStringContainsString('::warning::', $process->getOutput(), $case);
            }
        }
    }

    public function testCheckJobsSelectTheCopiesOnGitHubAndTheProxyDrillBuildsFromTheCopiedBase(): void
    {
        $workflow = $this->workflow('ci.yaml');
        $jobs = $workflow['jobs'];
        $selection = $this->step($jobs['static-checks'], self::MIRROR_SELECTION);
        self::assertSame('php scripts/ci-image-mirror.php select "$REGISTRY/${IMAGE_NAME%/*}" >> "$GITHUB_ENV"', $selection['run']);
        self::assertNull(self::writeKind($selection));
        self::assertArrayNotHasKey('continue-on-error', $selection);
        self::assertNotContains(self::MIRROR_SELECTION, array_column($jobs['quality-gate']['steps'], 'name'));
        $names = array_column($jobs['static-checks']['steps'], 'name');
        self::assertGreaterThan(array_search('Login to Container Registry', $names, true), array_search(self::MIRROR_SELECTION, $names, true));
        foreach ([self::context(self::GITHUB), self::context(self::GITHUB, 'pull_request'), self::context(self::GITHUB, 'pull_request', self::FORK)] as $context) {
            self::assertTrue(self::runs($selection, $context, $jobs['static-checks']));
        }
        foreach ([self::context(self::FORGEJO), self::context(self::FORGEJO, 'pull_request')] as $context) {
            self::assertFalse(self::runs($selection, $context, $jobs['static-checks']));
        }

        $tools = $this->directory . '/tools-selection';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/php', "#!/bin/sh\necho \"\$*\" >> \"\$CALL_LOG\"\n[ \"\$1\" != scripts/ci-image-mirror.php ] || echo \"BAANDER_TEST_REDIS_IMAGE=\$3/mirror-redis:7@sha256:" . str_repeat('a', 64) . "\"\n");
        file_put_contents($tools . '/docker', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$DOCKER_LOG\"\n");
        chmod($tools . '/php', 0755);
        chmod($tools . '/docker', 0755);
        $github = self::context(self::GITHUB);
        $environment = [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $this->directory . '/selection-calls',
            'DOCKER_LOG' => $this->directory . '/proxy-build',
            'GITHUB_ENV' => $this->directory . '/github-env',
            'REGISTRY' => self::interpolate($workflow['env']['REGISTRY'], $github),
            'IMAGE_NAME' => self::interpolate($workflow['env']['IMAGE_NAME'], $github),
            'CI_IMAGE' => 'baander-ci:101-1',
        ];
        new Process(['/bin/sh', '-e', '-c', $selection['run']], $this->directory, $environment)->mustRun();
        self::assertSame(['scripts/ci-image-mirror.php select ghcr.io/baander-app'], file($environment['CALL_LOG'], FILE_IGNORE_NEW_LINES));
        self::assertSame(['BAANDER_TEST_REDIS_IMAGE=ghcr.io/baander-app/mirror-redis:7@sha256:' . str_repeat('a', 64)], file($environment['GITHUB_ENV'], FILE_IGNORE_NEW_LINES));

        // A build context replaces a FROM only when it is keyed by the whole image reference, digest
        // included; each of the proxy Dockerfile's two bases has its own, selected independently.
        $proxy = $this->step($jobs['web-runtime-drills'], 'WebSocket proxy credential logging');
        $php = 'registry.baander.app/fixtures/php:1.0-zts@sha256:' . str_repeat('c', 64) . '=docker-image://ghcr.io/baander-app/mirror-fixtures-php:1.0-zts@sha256:' . str_repeat('c', 64);
        $base = 'registry.baander.app/fixtures/nginx:1.0@sha256:' . str_repeat('b', 64) . '=docker-image://ghcr.io/baander-app/mirror-fixtures-nginx:1.0@sha256:' . str_repeat('b', 64);
        foreach ([[false, false, []], [false, $base, ['--build-context', $base]], [$php, $base, ['--build-context', $php, '--build-context', $base]]] as [$phpContext, $baseContext, $arguments]) {
            new Process(['/bin/sh', '-e', '-c', $proxy['run']], $this->directory, [...$environment, 'BAANDER_CI_PROXY_PHP_CONTEXT' => $phpContext, 'BAANDER_CI_PROXY_BASE_CONTEXT' => $baseContext])->mustRun();
            self::assertSame(['build', ...$arguments, '-f', 'docker/nginx/Dockerfile.test', '-t', 'baander-ci:101-1-proxy', 'docker/nginx'], file($environment['DOCKER_LOG'], FILE_IGNORE_NEW_LINES));
        }
    }

    public function testForkPullRequestsRunGatesOnGitHubOnlyAndSkipEveryWriteStep(): void
    {
        $projectDir = dirname(__DIR__, 5);
        $pullRequestWorkflows = array_filter(self::documents($projectDir), static fn(array $entry, string $path): bool => str_starts_with($path, '.github/workflows/') && isset($entry['document']['on']['pull_request']), ARRAY_FILTER_USE_BOTH) |> array_keys(...);
        self::assertSame(['.github/workflows/android-emulator.yml', '.github/workflows/audio-core.yml', '.github/workflows/client-core.yml', '.github/workflows/ci.yaml', '.github/workflows/dsp-analysis.yaml', '.github/workflows/qt-media-cross.yaml', '.github/workflows/website.yaml'], $pullRequestWorkflows);
        foreach ($pullRequestWorkflows as $path) {
            foreach ($this->workflow(basename($path))['jobs'] as $jobName => $job) {
                $matrix = $job['strategy']['matrix']['include'][0] ?? [];
                $where = $path . ' ' . $jobName;
                self::assertSame(self::FORK_LABEL, self::interpolate($job['runs-on'], self::context(self::FORGEJO, 'pull_request', self::FORK, $matrix)), $where);
                self::assertSame('docker-cli', self::interpolate($job['runs-on'], self::context(self::FORGEJO, 'pull_request', matrix: $matrix)), $where);
                self::assertSame(self::interpolate($job['runs-on'], self::context(self::GITHUB, matrix: $matrix)), self::interpolate($job['runs-on'], self::context(self::GITHUB, 'pull_request', self::FORK, $matrix)), $where);
            }
        }

        $kinds = [];
        foreach (self::GATE_WORKFLOWS as $file) {
            foreach ($this->workflow($file)['jobs'] as $jobName => $job) {
                foreach ($job['steps'] as $step) {
                    if (!self::writes($step)) {
                        continue;
                    }
                    $kinds[self::writeKind($step)] = true;
                    foreach ([self::GITHUB, self::FORGEJO] as $server) {
                        self::assertFalse(self::runs($step, self::context($server, 'pull_request', self::FORK), $job), $file . ' ' . $jobName . ' ' . $step['name']);
                    }
                }
            }
        }
        ksort($kinds);
        self::assertSame(['cache save', 'comment', 'login', 'mirror', 'publish'], array_keys($kinds));

        $jobs = $this->workflow('ci.yaml')['jobs'];
        foreach (self::qualificationCommands() as [$job, $stepName]) {
            self::assertContains($jobs[$job]['if'] ?? null, [null, self::UNLESS_CANCELLED], $job);
            $received = self::context(self::GITHUB, 'pull_request', self::FORK) + ['steps' => ['images' => ['conclusion' => 'success']]];
            self::assertTrue(self::runs($this->step($jobs[$job], $stepName), $received));
        }
    }

    public function testAFailingCheckLeavesTheOtherJobsChecksToRun(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        foreach (array_diff(self::IMAGE_CONSUMERS, ['quality-gate']) as $jobName) {
            self::assertSame(['build'], $jobs[$jobName]['needs'], $jobName);
            self::assertArrayNotHasKey('if', $jobs[$jobName], $jobName);
            self::assertArrayNotHasKey('continue-on-error', $jobs[$jobName], $jobName);
        }
        self::assertSame(self::UNLESS_CANCELLED_WITH_IMAGES, $this->step($jobs['backend-shard'], 'PHPUnit with coverage')['if'] ?? null);
        self::assertSame(self::UNLESS_CANCELLED_WITH_IMAGES, $this->step($jobs['backend-runtime'], 'Messenger without Swoole')['if'] ?? null);
    }

    #[DataProvider('storeProvider')]
    public function testCachesAndBaselinesFollowTheEventOnEachForge(
        string $file,
        string $job,
        string $restore,
        string $save,
        string $package,
        bool $baseline,
        string $storeJob,
    ): void {
        $workflow = $this->workflow($file);
        $steps = $workflow['jobs'][$job]['steps'];
        $names = array_column($steps, 'name');
        $storeSteps = $workflow['jobs'][$storeJob]['steps'];
        $storeNames = array_column($storeSteps, 'name');
        $forges = ['GitHub' => self::GITHUB, 'Forgejo' => self::FORGEJO];
        foreach ($forges as $forge => $server) {
            $other = $forge === 'GitHub' ? 'Forgejo' : 'GitHub';
            $pullRequest = self::context($server, 'pull_request');
            $master = self::context($server) + self::HEAD_OF_MASTER;
            $scheduled = self::context($server, 'schedule') + self::HEAD_OF_MASTER;
            self::assertTrue(self::runs($this->step($workflow['jobs'][$job], $restore . ' on ' . $forge), $pullRequest), $forge);
            self::assertFalse(self::runs($this->step($workflow['jobs'][$job], $restore . ' on ' . $other), $pullRequest), $forge);
            self::assertSame(!$baseline, self::runs($this->step($workflow['jobs'][$job], $restore . ' on ' . $forge), $master), $forge);
            self::assertFalse(self::runs($this->step($workflow['jobs'][$storeJob], $save . ' on ' . $forge), $pullRequest), $forge);
            self::assertTrue(self::runs($this->step($workflow['jobs'][$storeJob], $save . ' on ' . $forge), $master), $forge);
            self::assertTrue(self::runs($this->step($workflow['jobs'][$storeJob], $save . ' on ' . $forge), $scheduled), $forge . ': a full run of master saves too');
            self::assertFalse(self::runs($this->step($workflow['jobs'][$storeJob], $save . ' on ' . $other), $master), $forge);
        }

        $githubRestore = $this->step($workflow['jobs'][$job], $restore . ' on GitHub');
        $githubSave = $this->step($workflow['jobs'][$storeJob], $save . ' on GitHub');
        self::assertMatchesRegularExpression('~^actions/cache/restore@[0-9a-f]{40}$~', $githubRestore['uses']);
        self::assertSame(str_replace('/restore@', '/save@', $githubRestore['uses']), $githubSave['uses']);
        self::assertSame($githubRestore['with']['path'], $githubSave['with']['path']);
        if ($baseline) {
            self::assertSame($package . '-${{ github.sha }}', $githubSave['with']['key']);
            self::assertSame($package . '-${{ github.sha }}', $githubRestore['with']['key']);
        } else {
            self::assertStringStartsWith($package . '-${{ hashFiles(', $githubRestore['with']['key']);
            self::assertSame('${{ steps.' . $githubRestore['id'] . '.outputs.cache-primary-key }}', $githubSave['with']['key']);
        }
        self::assertSame($package . '-', $githubRestore['with']['restore-keys']);

        $forgejoRestore = self::packageStoreCall($this->step($workflow['jobs'][$job], $restore . ' on Forgejo'), $workflow, $job);
        $forgejoSave = self::packageStoreCall($this->step($workflow['jobs'][$storeJob], $save . ' on Forgejo'), $workflow, $storeJob);
        self::assertSame($baseline ? ['fetch', 'store'] : ['restore', 'save'], [$forgejoRestore[0], $forgejoSave[0]]);
        self::assertSame([$package, $package], [$forgejoRestore[1], $forgejoSave[1]]);
        self::assertSame($forgejoRestore[2], $forgejoSave[2]);
        self::assertSame($forgejoRestore[3], $forgejoSave[3]);
        $githubPath = str_replace('~', '$HOME', $githubRestore['with']['path']);
        self::assertSame($baseline ? $githubPath . '/metrics.json' : $githubPath, $forgejoRestore[3]);

        $tooling = array_find_key($steps, static fn(array $step): bool => str_contains($step['run'] ?? '', 'composer --working-dir=scripts install'));
        self::assertNotNull($tooling, 'The job installs the standalone tooling before the package store runs.');
        self::assertTrue(self::runs($steps[$tooling], self::context(self::FORGEJO, 'pull_request')));
        self::assertLessThan(array_search($restore . ' on Forgejo', $names, true), $tooling);
        $storeTooling = array_find_key($storeSteps, static fn(array $step): bool => str_contains($step['run'] ?? '', 'composer --working-dir=scripts install'));
        self::assertIsInt($storeTooling);
        self::assertLessThan(array_search($save . ' on Forgejo', $storeNames, true), $storeTooling);

        if ($baseline) {
            $comment = $this->step($workflow['jobs'][$job], 'Post coverage comment (PR only)');
            self::assertGreaterThan(array_search($restore . ' on Forgejo', $names, true), array_search($comment['name'], $names, true));
            self::assertGreaterThan(array_search($restore . ' on GitHub', $names, true), array_search($comment['name'], $names, true));
            self::assertStringContainsString('var/coverage-baseline/metrics.json', $comment['run']);
            self::assertStringContainsString('JSON.parse(process.env.MASTER_JSON)', $comment['run'], 'The restored baseline reaches node as data.');
            self::assertStringNotContainsString('= $MASTER_JSON', $comment['run'], 'The restored baseline is never spliced into node source.');
            foreach ([self::GITHUB, self::FORGEJO] as $server) {
                self::assertTrue(self::runs($comment, self::context($server, 'pull_request')), $server);
                self::assertFalse(self::runs($comment, self::context($server)), $server);
                self::assertFalse(self::runs($comment, self::context($server, 'pull_request', self::FORK)), $server);
            }
            if ($storeJob === $job) {
                $stage = $this->step($workflow['jobs'][$job], 'Stage coverage baseline (master only)');
                self::assertStringContainsString('var/coverage-baseline/metrics.json', $stage['run']);
                self::assertLessThan(array_search($save . ' on GitHub', $names, true), array_search($stage['name'], $names, true));
                foreach ([self::GITHUB, self::FORGEJO] as $server) {
                    self::assertTrue(self::runs($stage, self::context($server)), $server);
                    self::assertFalse(self::runs($stage, self::context($server, 'pull_request')), $server);
                }
                return;
            }
            self::assertContains($job, $workflow['jobs'][$storeJob]['needs']);
            foreach (['GitHub' => self::GITHUB, 'Forgejo' => self::FORGEJO] as $forge => $server) {
                $handoff = $this->step($workflow['jobs'][$job], 'Hand the coverage metrics to publication on ' . $forge);
                $download = $this->step($workflow['jobs'][$storeJob], 'Download the coverage metrics on ' . $forge);
                self::assertSame('coverage/metrics.json', $handoff['with']['path']);
                self::assertSame(['name' => $handoff['with']['name'], 'path' => $githubPath], $download['with']);
                self::assertLessThan(array_search($save . ' on ' . $forge, $storeNames, true), array_search($download['name'], $storeNames, true));
                self::assertGreaterThan(array_search('Extract coverage metrics', $names, true), array_search($handoff['name'], $names, true));
                foreach ([$handoff, $download] as $step) {
                    self::assertTrue(self::runs($step, self::context($server) + self::HEAD_OF_MASTER), $step['name']);
                    self::assertTrue(self::runs($step, self::context($server, 'schedule') + self::HEAD_OF_MASTER), $step['name']);
                    self::assertFalse(self::runs($step, self::context($server, 'pull_request')), $step['name']);
                }
            }
        }
    }

    /**
     * A save placed after the checks inherits success() from all of them, so one failing check on master keeps
     * every later run on an outdated cache. Saving straight after the build ties the save to the build alone.
     */
    public function testBuildKitCacheIsSavedStraightAfterASuccessfulImageBuild(): void
    {
        $steps = $this->workflow('ci.yaml')['jobs']['build']['steps'];
        $names = array_column($steps, 'name');
        $replace = array_search("Replace BuildKit cache with this build's export", $names, true);
        self::assertIsInt($replace);
        self::assertSame('Build CI image', $names[$replace - 1]);

        $saves = array_slice($steps, $replace + 2, 2);
        self::assertSame("Check that this run's commit is the head of master", $steps[$replace + 1]['name']);
        self::assertSame(
            ['Save BuildKit cache (master only) on Forgejo', 'Save BuildKit cache (master only) on GitHub'],
            array_column($saves, 'name'),
        );
        foreach ($saves as $save) {
            self::assertDoesNotMatchRegularExpression('~\b(?:always|cancelled|failure|success)\(\)~', $save['if'], $save['name']);
        }
    }

    /** An exact hit is not saved again, so its build spends no time on an export; Forgejo has no exact hits. */
    public function testTheImageBuildExportsItsCacheUnlessTheRestoredOneMatches(): void
    {
        $job = $this->workflow('ci.yaml')['jobs']['build'];
        $build = $this->step($job, 'Build CI image');
        $replace = $this->step($job, "Replace BuildKit cache with this build's export");
        self::assertStringContainsString(" \\\n  \$CACHE_EXPORT \\\n", $build['run']);
        foreach ([
            'GitHub, exact hit' => [self::context(self::GITHUB) + self::cacheHit('buildkit-cache', 'true'), false],
            'GitHub, older entry' => [self::context(self::GITHUB) + self::cacheHit('buildkit-cache', 'false'), true],
            'GitHub, no entry' => [self::context(self::GITHUB) + self::cacheHit('buildkit-cache', ''), true],
            'Forgejo' => [self::context(self::FORGEJO), true],
        ] as $label => [$context, $exports]) {
            self::assertSame(
                $exports ? '--cache-to type=local,dest=/tmp/buildkit-cache-new,mode=max' : '',
                self::interpolate($build['env']['CACHE_EXPORT'], $context),
                $label,
            );
            self::assertSame($exports, self::runs($replace, $context), $label);
        }
    }

    public function testTheBuildKitCacheIsNamedAfterEverythingCopiedBeforeTheApplicationsSource(): void
    {
        $root = dirname(__DIR__, 5);
        $patterns = self::hashedFiles($this->step($this->workflow('ci.yaml')['jobs']['build'], 'Restore BuildKit cache on GitHub')['with']['key']);
        $sources = self::dockerfileSources((string) file_get_contents($root . '/Dockerfile'), 'ci');
        self::assertContains('packages/baander-disc-runtime', $sources);
        self::assertContains('docker/dev/xdebug-main.ini', $sources);
        // The image the ffmpeg stage starts from is a build argument that the catalog fills.
        foreach (['Dockerfile', '.dockerignore', 'packages/baander-configuration/resources/tooling-defaults.json', ...$sources] as $source) {
            self::assertFileExists($root . '/' . $source);
            self::assertTrue(
                array_any($patterns, static fn(string $pattern): bool => str_ends_with($pattern, '/**')
                    ? str_starts_with($source . '/', substr($pattern, 0, -2))
                    : fnmatch($pattern, $source, FNM_PATHNAME)),
                'The name of the BuildKit cache leaves out ' . $source . ', so a change of it would be built in every run.',
            );
        }
    }

    public function testAFailedDependencyCheckLeavesTheToolingSuiteToRun(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $dependencies = $this->step($jobs['static-checks'], 'Dependency checks');
        $tooling = $this->step($jobs['tooling-regressions'], 'PHP tooling regressions');
        self::assertStringContainsString('dependencies:local', $dependencies['run']);
        self::assertSame(['build'], $jobs['tooling-regressions']['needs']);
        self::assertSame(self::UNLESS_CANCELLED_WITH_IMAGES, $tooling['if'] ?? null);
        self::assertStringNotContainsString('dependencies:local', $tooling['run']);
    }

    public function testNodeSourceInWorkflowsCarriesNoExpansion(): void
    {
        $documents = self::documents(dirname(__DIR__, 5));
        self::assertSame([], self::nodeSourceViolations($documents));
    }

    #[DataProvider('nodeSourceProvider')]
    public function testNodeSourceScanRejectsExpansionsInsideTheSource(string $script, bool $violates): void
    {
        $documents = ['.github/workflows/synthetic.yaml' => ['source' => '', 'document' => ['jobs' => ['gate' => ['steps' => [['name' => 'Report', 'run' => $script]]]]]]];
        $violations = self::nodeSourceViolations($documents);
        self::assertCount($violates ? 1 : 0, $violations, implode("\n", $violations));
        if ($violates) {
            self::assertStringStartsWith('.github/workflows/synthetic.yaml, job gate, step "Report": ', $violations[0]);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function nodeSourceProvider(): iterable
    {
        yield 'shell variable in double quotes' => ["COMMENT=\$(node -e \"\n  const mas = \$MASTER_JSON;\n\")", true];
        yield 'braced variable in double quotes' => ['node -e "console.log(${VALUE})"', true];
        yield 'command substitution in double quotes' => ['node --eval "console.log($(cat metrics.json))"', true];
        yield 'backquoted command in double quotes' => ['node -p "`cat metrics.json`"', true];
        yield 'flag before the source' => ['node --input-type=module -e "console.log($VALUE)"', true];
        yield 'Actions expression in single quotes' => ['node -e \'console.log("${{ github.actor }}")\'', true];
        yield 'Actions expression in print source' => ['node --print \'"${{ github.head_ref }}"\'', true];
        yield 'value passed as an argument' => ['ESCAPED=$(node -e "process.stdout.write(JSON.stringify(process.argv[1]))" "$COMMENT")', false];
        yield 'environment read as data' => ['node -e "const mas = JSON.parse(process.env.MASTER_JSON);"', false];
        yield 'escaped dollar in double quotes' => ['node -e "console.log(\'\\$5\')"', false];
        yield 'shell syntax in single quotes' => ['node -e \'const re = /^$(x)/; console.log("$HOME")\'', false];
        yield 'combined print and eval flag' => ['node -pe "$VALUE"', true];
        yield 'eval flag with an equals sign' => ['node --eval="console.log($VALUE)"', true];
        yield 'print flag with an equals sign' => ['node --print=\'"${{ github.head_ref }}"\'', true];
        yield 'flag after a line continuation' => ["node \\\n    -e \"console.log(\$VALUE)\"", true];
        yield 'double-quoted segment spliced into a single-quoted source' => ['node -e \'const mas = \'"$MASTER_JSON"\';\'', true];
        yield 'bare source word' => ['node -e $SCRIPT', true];
        yield 'unquoted heredoc as the program' => ["node - <<EOF\nconsole.log('\$VALUE');\nEOF", true];
        yield 'quoted heredoc as the program' => ["node <<'EOF'\nconsole.log('\$VALUE');\nEOF", false];
        yield 'Actions expression in a quoted heredoc' => ["node <<'EOF'\nconsole.log('\${{ github.actor }}');\nEOF", true];
        yield 'script reading an unquoted heredoc as input' => ["node report.js <<EOF\n\$VALUE\nEOF", false];
    }

    public function testBackendCoverageRunsGetTheCoverageBudget(): void
    {
        $coverageSteps = 0;
        foreach ($this->workflow('ci.yaml')['jobs'] as $jobName => $job) {
            foreach ($job['steps'] ?? [] as $step) {
                $run = $step['run'] ?? '';
                if (preg_match('~\bphp scripts/test\.php run backend\s~', $run) !== 1 || !str_contains($run, '--coverage-')) {
                    continue;
                }
                $coverageSteps++;
                $budget = $step['env']['BAANDER_TEST_TIMEOUT']
                    ?? (preg_match('~\bBAANDER_TEST_TIMEOUT=(\d+)~', $run, $match) === 1 ? $match[1] : null);
                self::assertNotNull($budget, "$jobName: {$step['name']} sets no backend budget");
                self::assertGreaterThanOrEqual(5400, (int) $budget, "$jobName: {$step['name']}");
            }
        }
        self::assertGreaterThan(0, $coverageSteps);
    }

    /** @return iterable<string, array{string, string, string, string, string, bool, string}> */
    public static function storeProvider(): iterable
    {
        yield 'backend BuildKit cache' => ['ci.yaml', 'build', 'Restore BuildKit cache', 'Save BuildKit cache (master only)', 'buildkit-cache-backend', false, 'build'];
        yield 'backend coverage baseline' => ['ci.yaml', 'quality-gate', 'Restore coverage baseline (PR only)', 'Store baseline (master only)', 'coverage-backend', true, 'build-and-push'];
        yield 'frontend Yarn cache' => ['ci.yaml', 'frontend-quality', 'Restore yarn cache', 'Update yarn cache (master only)', 'yarn-cache-frontend', false, 'frontend-quality'];
        yield 'frontend coverage baseline' => ['ci.yaml', 'frontend-quality', 'Restore coverage baseline (PR only)', 'Store baseline (master only)', 'coverage-frontend', true, 'frontend-quality'];
    }

    public function testYarnCacheRestoresIntoTheJobUsersYarnCacheBeforeTheFirstInstall(): void
    {
        $workflow = $this->workflow('ci.yaml');
        $job = $workflow['jobs']['frontend-quality'];
        self::assertSame('~/.yarn/berry/cache', $this->step($job, 'Restore yarn cache on GitHub')['with']['path']);
        self::assertSame(
            ['restore', 'yarn-cache-frontend', 'yarn-cache.tar.zst', '$HOME/.yarn/berry/cache'],
            self::packageStoreCall($this->step($job, 'Restore yarn cache on Forgejo'), $workflow, 'frontend-quality'),
        );
        $names = array_column($job['steps'], 'name');
        $firstInstall = array_find_key($job['steps'], static fn(array $step): bool => str_contains($step['run'] ?? '', 'yarn install'));
        self::assertIsInt($firstInstall);
        foreach (['Restore yarn cache on GitHub', 'Restore yarn cache on Forgejo'] as $restore) {
            self::assertLessThan($firstInstall, array_search($restore, $names, true), $restore);
        }
    }

    public function testTheYarnCacheIsNamedAfterTheLockOfEveryInstall(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $key = $this->step($jobs['frontend-quality'], 'Restore yarn cache on GitHub')['with']['key'];
        self::assertSame($key, $this->step($jobs['reader-browsers'], 'Restore yarn cache on GitHub')['with']['key']);
        $locks = self::hashedFiles($key);
        foreach ($jobs['frontend-quality']['steps'] as $step) {
            if (str_contains($step['run'] ?? '', 'yarn install')) {
                self::assertContains($step['working-directory'] . '/yarn.lock', $locks);
            }
        }
        self::assertSame(1, preg_match('~^for directory in (.+); do$~m', $this->step($jobs['reader-browsers'], 'Install the web, shared and book view dependencies')['run'], $directories));
        foreach (explode(' ', $directories[1]) as $directory) {
            self::assertContains($directory . '/yarn.lock', $locks);
        }
        foreach ($locks as $lock) {
            self::assertFileExists(dirname(__DIR__, 5) . '/' . $lock);
        }
    }

    /** Java takes the home directory from the password file, and GitHub sets HOME to another one in a job container. */
    public function testACacheUnderTheHomeDirectoryIsTheContainerUsersOwn(): void
    {
        $checked = 0;
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            foreach ($document['jobs'] ?? [] as $name => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    if (isset($job['container']) && str_starts_with($step['uses'] ?? '', 'actions/cache') && str_starts_with($step['with']['path'], '~')) {
                        ++$checked;
                        self::assertSame('/root', $job['env']['HOME'] ?? null, $path . ' ' . $name . ' ' . $step['name']);
                    }
                }
            }
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testTheQtClientGetsItsMediaPrefixFromAJobThatBuildsAMissingOne(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $release = $this->workflow('qt-packages.yaml')['jobs'];
        foreach ([[$jobs, 'qt-media-prefix', 'qt-client-quality', 'the Qt client'], [$release, 'media-prefix', 'build-linux-rpm', 'the Linux RPM']] as [$all, $producerName, $consumerName, $reader]) {
            $producer = $all[$producerName];
            $consumer = $all[$consumerName];
            self::assertSame([$producerName], $consumer['needs']);
            self::assertArrayNotHasKey('actions', $consumer['permissions'], $consumerName);
            self::assertSame(self::MEDIA_PREFIX_ACTION, $this->step($producer, 'Restore or build the media prefix')['uses']);
            $names = array_column($producer['steps'], 'name');
            $pack = $this->step($producer, 'Pack the media prefix');
            $unpack = $this->step($consumer, 'Unpack and check the FFmpeg and libmpv prefix');
            foreach ($producerName === 'qt-media-prefix' ? [' on GitHub', ' on Forgejo'] : [''] as $forge) {
                $upload = $this->step($producer, 'Hand the media prefix to ' . $reader . $forge);
                $order = ['Restore or build the media prefix', $pack['name'], $upload['name']];
                self::assertSame($order, array_intersect($names, $order) |> array_values(...));
                self::assertSame(
                    ['name' => $upload['with']['name'], 'path' => '/tmp/qt-media-prefix'],
                    $this->step($consumer, 'Download the media prefix' . $forge)['with'],
                );
            }

            // The prefix has programs and versioned library links, which an artifact alone would lose.
            $workspace = $this->directory . '/' . $consumerName;
            $prefix = $workspace . '/build/' . self::MEDIA_PREFIX;
            new Filesystem()->mkdir([$prefix . '/lib', $workspace . '/client/docker/ffmpeg', $workspace . '/tmp/qt-media-prefix']);
            file_put_contents($prefix . '/lib/libmpv.so.2', 'library');
            chmod($prefix . '/lib/libmpv.so.2', 0755);
            symlink('libmpv.so.2', $prefix . '/lib/libmpv.so');
            file_put_contents($workspace . '/client/docker/ffmpeg/qt-media-check.sh', "printf '%s\\n' \"\$@\" > checked\n");
            new Process(['/bin/sh', '-e', '-c', str_replace('/tmp/', $workspace . '/tmp/', $pack['run'])], $workspace . '/build')->mustRun();
            new Filesystem()->rename($workspace . '/tmp/' . basename($upload['with']['path']), $workspace . '/tmp/qt-media-prefix/' . basename($upload['with']['path']));
            new Process(['/bin/sh', '-e', '-c', str_replace('/tmp/', $workspace . '/tmp/', $unpack['run'])], $workspace . '/client', [
                'QT_MEDIA_PREFIX' => self::MEDIA_PREFIX,
                'QT_MEDIA_CACHE_PREFIX' => self::MEDIA_PREFIX,
            ])->mustRun();
            $library = $workspace . '/client/' . self::MEDIA_PREFIX . '/lib/libmpv.so';
            self::assertSame('libmpv.so.2', readlink($library));
            self::assertTrue(is_executable($library));
            self::assertSame("--prefix\n" . $workspace . '/client/' . self::MEDIA_PREFIX . "\n", file_get_contents($workspace . '/client/checked'));
        }
        self::assertArrayNotHasKey('packages', $jobs['qt-client-quality']['permissions']);
        self::assertSame('false', $this->step($release['media-prefix'], 'Restore or build the media prefix')['with']['cache'], 'A release takes no cache, and the prefix of an older tag must not become the newest entry.');
    }

    public function testTheMediaPrefixActionBuildsWhatTheStoresLack(): void
    {
        $action = Yaml::parseFile(dirname(__DIR__, 5) . '/.github/actions/qt-media-prefix/action.yml')['runs'];
        $restore = $this->step($action, 'Restore the Qt media prefix on GitHub');
        $clean = $this->step($action, 'Free host disk before a build on GitHub');
        $build = $this->step($action, 'Build the Qt media prefix unless it is there');
        $save = $this->step($action, 'Save the Qt media prefix (master only) on GitHub');
        self::assertSame([$restore, $clean, $build, $save], $action['steps']);
        self::assertSame(self::MEDIA_PREFIX, $restore['with']['path']);
        self::assertSame(['path' => self::MEDIA_PREFIX, 'key' => '${{ steps.cache.outputs.cache-primary-key }}'], $save['with']);
        self::assertArrayNotHasKey('if', $build);

        $inputs = static fn(string $cache): array => ['inputs' => ['cache' => $cache]];
        foreach ([
            'GitHub master, missing' => [self::cacheHit('cache', '') + $inputs('true') + self::context(self::GITHUB), true, true, true],
            'GitHub master, there' => [self::cacheHit('cache', 'true') + $inputs('true') + self::context(self::GITHUB), true, false, false],
            'GitHub master, a release' => [self::cacheHit('cache', '') + $inputs('false') + self::context(self::GITHUB), false, true, false],
            'GitHub pull request, missing' => [self::cacheHit('cache', '') + $inputs('true') + self::context(self::GITHUB, 'pull_request'), true, true, false],
            'GitHub fork, missing' => [self::cacheHit('cache', '') + $inputs('true') + self::context(self::GITHUB, 'pull_request', self::FORK), true, true, false],
            'Forgejo master' => [$inputs('true') + self::context(self::FORGEJO), false, false, false],
        ] as $label => [$context, $restores, $cleans, $saves]) {
            self::assertSame($restores, self::runs($restore, $context), $label);
            self::assertSame($cleans, self::runs($clean, $context), $label);
            self::assertSame($saves, self::runs($save, $context), $label);
        }

        $tools = $this->directory . '/tools';
        $export = $this->directory . '/export';
        new Filesystem()->mkdir([$tools, $this->directory . '/work']);
        file_put_contents($tools . '/docker', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$CALL_LOG\"\nmkdir -p \"\$EXPORT/opt/baander/qt-media/share/baander-qt-media\"\necho built > \"\$EXPORT/opt/baander/qt-media/share/baander-qt-media/provenance.txt\"\n");
        chmod($tools . '/docker', 0755);
        $run = fn(): string => new Process(['/bin/sh', '-e', '-c', str_replace('/tmp/qt-media-export', $export, $build['run'])], $this->directory . '/work', [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $this->directory . '/calls',
            'EXPORT' => $export,
        ])->mustRun()->getOutput();
        // A store may hand back an empty or broken directory.
        new Filesystem()->mkdir($this->directory . '/work/' . self::MEDIA_PREFIX . '/lib');
        $run();
        self::assertSame("built\n", file_get_contents($this->directory . '/work/' . self::MEDIA_PREFIX . '/share/baander-qt-media/provenance.txt'));
        self::assertDirectoryDoesNotExist($this->directory . '/work/' . self::MEDIA_PREFIX . '/lib');
        self::assertStringContainsString('--target qt-media-dist --output type=local,dest=' . $export . ' .', (string) file_get_contents($this->directory . '/calls'));
        new Filesystem()->remove($this->directory . '/calls');
        self::assertStringContainsString('is there', $run());
        self::assertFileDoesNotExist($this->directory . '/calls', 'A prefix that is there is not built again.');

        $image = $this->workflow('ffmpeg.yaml');
        self::assertSame(self::MEDIA_PREFIX_ACTION, $this->step($image['jobs']['build'], 'Restore or build the Qt media prefix')['uses']);
        self::assertSame([], array_values(array_diff(self::hashedFiles($restore['with']['key']), $image['on']['push']['paths'])), 'A change of the key has to start the build that no newer push cancels.');
    }

    /** GitHub may evict an entry at any time, so a job that restores the media libraries can build them as well. */
    public function testNoJobDependsOnACacheThatGitHubMayEvict(): void
    {
        $restores = [];
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            foreach ($document['jobs'] ?? ['action' => $document['runs']] as $name => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    if (!str_starts_with($step['uses'] ?? '', 'actions/cache@') && !str_starts_with($step['uses'] ?? '', 'actions/cache/restore@')) {
                        continue;
                    }
                    $where = $path . ' ' . $name . ' ' . $step['name'];
                    self::assertArrayNotHasKey('fail-on-cache-miss', $step['with'], $where);
                    if ($step['with']['path'] === self::MEDIA_PREFIX) {
                        $restores[] = $path;
                        self::assertTrue(
                            array_any($job['steps'], static fn(array $other): bool => preg_match('~--target qt-media-dist|build-qt-media-native\.py~', $other['run'] ?? '') === 1),
                            $where . ' has no step that builds a missing prefix.',
                        );
                    }
                }
            }
        }
        self::assertContains('.github/actions/qt-media-prefix/action.yml', $restores);
    }

    public function testTheCleanUpListsEveryCacheThatAWorkflowSaves(): void
    {
        $prune = $this->workflow('prune-caches.yaml');
        $listed = preg_split('~\s+~', trim($prune['jobs']['prune']['steps'][0]['env']['CACHE_NAMES']));
        $documents = self::documents(dirname(__DIR__, 5));
        $saves = self::savedCaches($documents);
        $saved = array_merge(...array_values($saves)) |> array_keys(...);
        sort($saved);
        self::assertSame($saved, $listed, 'prune-caches.yaml lists each name that a workflow saves, sorted; GitHub keeps every entry of a name that is missing there.');
        foreach ($listed as $name) {
            $matches = array_filter($listed, static fn(string $other): bool => str_starts_with($other, $name));
            self::assertCount(1, $matches, 'Restoring ' . $name . ' would take entries of the longer name.');
        }

        $workflows = array_map(fn(string $path): string => $this->workflow(basename($path))['name'], array_keys($saves));
        sort($workflows);
        $triggers = $prune['on']['workflow_run']['workflows'];
        sort($triggers);
        self::assertSame($workflows, $triggers, 'The clean-up follows every workflow that saves a cache.');
    }

    public function testOnlySmallCachesAreNamedAfterTheCommit(): void
    {
        $named = [];
        $documents = self::documents(dirname(__DIR__, 5));
        foreach (self::savedCaches($documents) as $keys) {
            foreach ($keys as $name => $key) {
                if (preg_match('~\bgithub\.(?:sha|run_id|run_number|run_attempt)\b~', $key) === 1) {
                    $named[] = $name;
                    self::assertMatchesRegularExpression(self::NAMED_AFTER_THE_COMMIT, $name, 'A large cache is named after its contents; one named after the commit is uploaded again with every push.');
                }
            }
        }
        self::assertContains('qt-compiler-cache-', $named);
    }

    public function testACacheThatWasRestoredUnchangedIsNotSavedAgain(): void
    {
        $saves = 0;
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            foreach ($document['jobs'] ?? ['action' => $document['runs']] as $name => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    // A job that restores no entry of its commit, such as the one that stores a baseline, names the commit itself.
                    if (!str_starts_with($step['uses'] ?? '', 'actions/cache/save@') || str_contains($step['with']['key'], 'github.sha')) {
                        continue;
                    }
                    ++$saves;
                    $where = $path . ' ' . $name . ' ' . $step['name'];
                    $restore = array_find($job['steps'], static fn(array $other): bool => str_starts_with($other['uses'] ?? '', 'actions/cache/restore@') && $other['with']['path'] === $step['with']['path']);
                    self::assertNotNull($restore, $where);
                    self::assertContains($step['with']['key'], [$restore['with']['key'], '${{ steps.' . $restore['id'] . '.outputs.cache-primary-key }}'], $where);
                    $context = static fn(string $hit): array => array_replace_recursive(
                        self::context(self::GITHUB, matrix: $job['strategy']['matrix']['include'][0] ?? []),
                        self::HEAD_OF_MASTER,
                        self::cacheHit($restore['id'], $hit),
                        ['inputs' => ['cache' => 'true']],
                    );
                    foreach (['false' => true, 'true' => false] as $hit => $expected) {
                        $restored = $context($hit);
                        self::assertSame($expected, self::runs($step, $restored, $job), $where . ' with cache-hit=' . $hit);
                    }
                }
            }
        }
        self::assertGreaterThan(7, $saves);
    }

    public function testOnlyTheCleanUpMayDeleteCachesAndItRunsNoCodeOfOthers(): void
    {
        $holders = [];
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            foreach ([$document, ...array_values($document['jobs'] ?? [])] as $scope) {
                if (($scope['permissions']['actions'] ?? null) === 'write' || ($scope['permissions'] ?? null) === 'write-all') {
                    $holders[] = $path;
                }
            }
        }
        self::assertSame(['.github/workflows/prune-caches.yaml'], $holders);

        $workflow = $this->workflow('prune-caches.yaml');
        self::assertSame(['workflow_run' => ['workflows' => $workflow['on']['workflow_run']['workflows'], 'types' => ['completed'], 'branches' => ['master']]], $workflow['on'], 'A cancelled run has completed too.');
        self::assertSame([], $workflow['permissions']);
        self::assertSame(['prune'], array_keys($workflow['jobs']));
        $job = $workflow['jobs']['prune'];
        self::assertSame(['actions' => 'write'], $job['permissions']);
        self::assertArrayNotHasKey('container', $job);
        self::assertCount(1, $job['steps']);
        self::assertArrayNotHasKey('uses', $job['steps'][0]);
        self::assertStringNotContainsString('github.event.', (string) json_encode($job['steps'], JSON_THROW_ON_ERROR), 'The run that started it may come from a fork.');
        self::assertTrue(self::runs($job['steps'][0], self::context(self::GITHUB, 'workflow_run'), $job));
        self::assertFalse(self::runs($job['steps'][0], self::context(self::FORGEJO, 'workflow_run'), $job));
    }

    /**
     * @param array<string, string> $settings
     * @param list<string> $deleted
     */
    #[DataProvider('cleanUpCases')]
    public function testTheCleanUpKeepsTheNewestEntryOfEachCacheOnMaster(array $settings, bool $succeeds, array $deleted): void
    {
        $step = $this->workflow('prune-caches.yaml')['jobs']['prune']['steps'][0];
        $tools = $this->directory . '/tools';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/curl', <<<'SH'
            #!/bin/sh
            for argument in "$@"; do url="$argument"; done
            case "$*" in
                *"--request DELETE"*)
                    echo "${url##*/}" >> "$CALL_LOG"
                    printf '%s' "$DELETE_STATUS"
                    ;;
                *)
                    echo "${url#*\?}" >> "$LIST_LOG"
                    [ -z "$LIST_FAILS" ] || exit 22
                    [ -z "$LIST_ANSWER" ] || { echo "$LIST_ANSWER"; exit 0; }
                    case "$url" in
                        *"key=buildkit-cache-backend-&"*) echo '{"actions_caches":[{"id":3,"key":"buildkit-cache-backend-c"},{"id":2,"key":"buildkit-cache-backend-b"},{"id":1,"key":"buildkit-cache-backend-a"}]}' ;;
                        *"key=yarn-cache-frontend-&"*) echo '{"actions_caches":[{"id":9,"key":"yarn-cache-frontend-a"}]}' ;;
                        *) echo '{"actions_caches":[]}' ;;
                    esac
                    ;;
            esac
            SH);
        chmod($tools . '/curl', 0755);
        self::assertSame('bash', $step['shell'], 'GitHub sets pipefail only for a step that names bash.');
        $process = new Process(['/bin/bash', '-eo', 'pipefail', '-c', $step['run']], $this->directory, [
            'PATH' => $tools . ':' . getenv('PATH'),
            'GITHUB_API_URL' => 'https://api.baander.app',
            'GITHUB_REPOSITORY' => self::REPOSITORY,
            'GH_TOKEN' => 'local-test-token',
            'CACHE_NAMES' => $step['env']['CACHE_NAMES'],
            'CALL_LOG' => $this->directory . '/deleted',
            'LIST_LOG' => $this->directory . '/listed',
            'DELETE_STATUS' => '204',
            'LIST_FAILS' => '',
            'LIST_ANSWER' => '',
            ...$settings,
        ]);
        self::assertSame($succeeds, $process->run() === 0, $process->getOutput() . $process->getErrorOutput());
        self::assertSame($deleted, is_file($this->directory . '/deleted') ? file($this->directory . '/deleted', FILE_IGNORE_NEW_LINES) : []);
        // Another order would keep an older entry, and another ref would touch the entries of pull requests.
        foreach ((array) file($this->directory . '/listed', FILE_IGNORE_NEW_LINES) as $query) {
            self::assertMatchesRegularExpression('~^ref=refs/heads/master&key=[\w-]+-&sort=created_at&direction=desc&per_page=100$~', $query);
        }
    }

    /** @return iterable<string, array{array<string, string>, bool, list<string>}> */
    public static function cleanUpCases(): iterable
    {
        yield 'older entries go' => [[], true, ['2', '1']];
        yield 'an entry that GitHub evicted in the meantime' => [['DELETE_STATUS' => '404'], true, ['2', '1']];
        yield 'a refused deletion' => [['DELETE_STATUS' => '403'], false, ['2']];
        yield 'a list that GitHub refuses' => [['LIST_FAILS' => '1'], false, []];
        yield 'an answer that is no list' => [['LIST_ANSWER' => '<html>'], false, []];
    }

    public function testTheQtClientJobKeepsItsCompilerCacheOnGitHubAndSavesItBeforeItsTests(): void
    {
        $job = $this->workflow('ci.yaml')['jobs']['qt-client-quality'];
        $restore = $this->step($job, 'Restore compiler cache on GitHub');
        $build = $this->step($job, 'Build the Qt client');
        $save = $this->step($job, 'Save compiler cache (master only) on GitHub');
        $names = array_column($job['steps'], 'name');
        self::assertSame(
            [$restore['name'], $build['name'], $save['name'], 'Qt Test and Qt Quick Test'],
            array_slice($names, (int) array_search($restore['name'], $names, true), 4),
            'A failing test must not leave later runs on an old cache.',
        );
        self::assertSame(str_replace('/restore@', '/save@', $restore['uses']), $save['uses']);
        self::assertSame($restore['with']['path'], $save['with']['path']);
        self::assertSame('qt-compiler-cache-${{ github.sha }}', $restore['with']['key']);
        self::assertSame('${{ steps.' . $restore['id'] . '.outputs.cache-primary-key }}', $save['with']['key']);
        self::assertSame('qt-compiler-cache-', $restore['with']['restore-keys']);
        self::assertStringContainsString('CCACHE_DIR="$PWD/' . $restore['with']['path'] . '"', $build['run']);

        foreach ([
            'GitHub master' => [self::context(self::GITHUB), true, true],
            'GitHub pull request' => [self::context(self::GITHUB, 'pull_request'), true, false],
            'GitHub fork pull request' => [self::context(self::GITHUB, 'pull_request', self::FORK), true, false],
            'Forgejo master' => [self::context(self::FORGEJO), false, false],
        ] as $label => [$context, $restores, $saves]) {
            self::assertSame($restores, self::runs($restore, $context, $job), $label);
            self::assertSame($saves, self::runs($save, $context, $job), $label);
        }
    }

    public function testHostDiskCleanupRunsOnlyOnGitHubBeforeTheDiskHeavyJobs(): void
    {
        $workflow = $this->workflow('ci.yaml');
        foreach (['build', 'production-image', ...self::IMAGE_CONSUMERS] as $jobName) {
            $step = $workflow['jobs'][$jobName]['steps'][0];
            self::assertSame('Free host disk on GitHub', $step['name']);
            self::assertTrue(self::runs($step, self::context(self::GITHUB)));
            self::assertTrue(self::runs($step, self::context(self::GITHUB, 'pull_request', self::FORK)));
            self::assertFalse(self::runs($step, self::context(self::FORGEJO)));

            $tools = $this->directory . '/tools-' . $jobName;
            new Filesystem()->mkdir($tools);
            file_put_contents($tools . '/docker', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$CALL_LOG\"\n");
            chmod($tools . '/docker', 0755);
            $log = $this->directory . '/cleanup-' . $jobName;
            $github = self::context(self::GITHUB);
            new Process(['/bin/sh', '-e', '-c', self::interpolate($step['run'], $github)], $this->directory, [
                'PATH' => $tools . ':' . getenv('PATH'),
                'CALL_LOG' => $log,
                'REGISTRY' => self::interpolate($workflow['env']['REGISTRY'], $github),
                'IMAGE_NAME' => self::interpolate($workflow['env']['IMAGE_NAME'], $github),
            ])->mustRun();
            $arguments = file($log, FILE_IGNORE_NEW_LINES);
            self::assertSame(['run', '--rm'], array_slice($arguments, 0, 2));
            self::assertContains(self::interpolate($workflow['jobs']['quality-gate']['container']['image'], $github), $arguments);
            foreach (['/usr/share/dotnet', '/usr/local/lib/android', '/opt/ghc', '/opt/hostedtoolcache'] as $directory) {
                self::assertNotEmpty(preg_grep('~^' . preg_quote($directory, '~') . ':/~', $arguments), $directory);
            }
            self::assertSame('/bin/sh', $arguments[array_search('--entrypoint', $arguments, true) + 1]);
            $script = $arguments[array_search('-c', $arguments, true) + 1];
            // 40 GiB is 41943040 KiB, the unit of df -Pk.
            self::assertFalse($this->cleanupDeletes($script, '41943040'), $jobName . ' keeps the toolchains at 40 GiB free.');
            self::assertTrue($this->cleanupDeletes($script, '41943039'), $jobName . ' deletes below 40 GiB free.');
            self::assertTrue($this->cleanupDeletes($script, 'unknown'), $jobName . ' deletes when df reports no number.');
        }
    }

    private function cleanupDeletes(string $script, string $availableKib): bool
    {
        $tools = $this->directory . '/cleanup-tools';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/df', "#!/bin/sh\necho 'Filesystem 1024-blocks Used Available Capacity Mounted on'\necho \"/dev/root 152043520 37748736 \$AVAILABLE_KIB 25% /host\"\n");
        file_put_contents($tools . '/find', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$FIND_LOG\"\n");
        chmod($tools . '/df', 0755);
        chmod($tools . '/find', 0755);
        $log = $this->directory . '/cleanup-find-' . $availableKib;
        new Filesystem()->remove($log);
        new Process(['/bin/sh', '-c', $script], $this->directory, [
            'PATH' => $tools . ':' . getenv('PATH'),
            'AVAILABLE_KIB' => $availableKib,
            'FIND_LOG' => $log,
        ])->mustRun();
        if (!is_file($log)) {
            return false;
        }
        self::assertSame(['/cleanup', '-mindepth', '2', '-delete'], file($log, FILE_IGNORE_NEW_LINES));
        return true;
    }

    public function testAudioCoreJobsSkipOnForgejoAndKeepTheirHostedLabelsOnGitHub(): void
    {
        $jobs = $this->workflow('audio-core.yml')['jobs'];
        $labels = [];
        foreach ($jobs['build']['strategy']['matrix']['include'] as $entry) {
            self::assertSame('docker-cli', self::interpolate($jobs['build']['runs-on'], self::context(self::FORGEJO, matrix: $entry)));
            $labels[] = self::interpolate($jobs['build']['runs-on'], self::context(self::GITHUB, matrix: $entry));
        }
        self::assertSame(['ubuntu-latest', 'windows-2022', 'macos-15-intel', 'macos-latest'], $labels);
        foreach ($jobs as $name => $job) {
            self::assertStringContainsString(self::FORGE, $job['if'], $name);
            self::assertSame('docker-cli', self::interpolate($job['runs-on'], self::context(self::FORGEJO, matrix: ['os' => 'macos-latest'])), $name);
            self::assertSame(self::FORK_LABEL, self::interpolate($job['runs-on'], self::context(self::FORGEJO, 'pull_request', self::FORK, ['os' => 'macos-latest'])), $name);
            self::assertFalse(self::condition($job['if'], self::context(self::FORGEJO)), $name);
        }
    }

    public function testTheQtPackagesAreBuiltOnEachSystemAndOnlyATagReachesTheSigningSecrets(): void
    {
        $workflow = $this->workflow('qt-packages.yaml');
        ['desktop' => $desktop, 'media-prefix' => $prefix, 'build-linux-rpm' => $rpm, 'publish-release' => $publish] = $workflow['jobs'];
        $targets = array_column($desktop['strategy']['matrix']['include'], null, 'target');
        self::assertSame(['windows-x86_64', 'macos-arm64', 'macos-x86_64'], array_keys($targets));
        self::assertFalse($desktop['strategy']['fail-fast'], 'A target that fails hides the others.');
        self::assertSame(['build-linux-rpm', 'desktop'], $publish['needs']);
        // A target can go with its entry alone: outside the matrix nothing names one.
        unset($desktop['strategy']);
        foreach (array_keys($targets) as $target) {
            self::assertStringNotContainsString($target, Yaml::dump($desktop, 8));
        }

        $tag = self::context(self::GITHUB);
        $tag['github']['ref'] = 'refs/tags/v1.2.3';
        $byHand = self::context(self::GITHUB, 'workflow_dispatch');
        $byHand['github']['ref'] = 'refs/heads/some-branch';
        $runs = [
            'tag' => [$tag, 'true'],
            'master' => [self::context(self::GITHUB), 'false'],
            'pull request' => [self::context(self::GITHUB, 'pull_request'), 'false'],
            'by hand' => [$byHand, 'false'],
            'a tag by hand' => [['inputs' => ['tag' => 'v1.2.3']] + $byHand, 'true'],
        ];
        $secretSteps = array_filter($desktop['steps'], static fn(array $step): bool => str_contains(Yaml::dump($step, 8), 'secrets.'));
        $cacheSteps = array_filter($desktop['steps'], static fn(array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache/'));
        $uploads = array_filter($desktop['steps'], static fn(array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@'));
        self::assertSame(['Import signing identity (optional)'], array_column($secretSteps, 'name'));
        self::assertSame(
            substr_count(Yaml::dump($workflow, 8), 'secrets.QT_MACOS_'),
            substr_count(Yaml::dump(array_values($secretSteps), 8), 'secrets.QT_MACOS_'),
            'The signing secrets are read outside the step that signs.',
        );
        self::assertCount(4, $cacheSteps);
        self::assertCount(3, $uploads);
        // A file that was uploaded as it is, such as the ZIP, must not be unpacked on its way into the release.
        foreach ($uploads as $step) {
            self::assertFalse($step['with']['archive'], $step['name']);
        }
        self::assertTrue($this->step($publish, 'Download the packages for Windows and macOS')['with']['skip-decompress']);
        // Nobody gets a package that did not start.
        $starts = array_filter($desktop['steps'], static fn(array $step): bool => str_starts_with($step['name'], 'Start the packaged app on '));
        self::assertCount(2, $starts);
        self::assertGreaterThan(max(array_keys($starts)), min(array_keys($uploads)));
        foreach ([...$starts, ...$uploads] as $step) {
            self::assertArrayNotHasKey('continue-on-error', $step, $step['name']);
            self::assertDoesNotMatchRegularExpression('/\\b(?:always|failure|cancelled)\\(/', $step['if'], $step['name']);
        }
        foreach ($runs as $label => [$context, $release]) {
            self::assertSame($release, self::interpolate($desktop['env']['RELEASE'], $context), $label);
            $context['env']['RELEASE'] = $release;
            $released = $release === 'true';
            self::assertSame($label === 'tag' ? 'qt-release' : '', self::interpolate($desktop['environment'], $context), $label);
            self::assertSame($released, self::condition($prefix['if'], $context), $label);
            self::assertSame($released, self::condition($rpm['if'], $context), $label);
            self::assertSame($released, self::condition($publish['if'], $context), $label);
            foreach ($targets as $target) {
                $context['matrix'] = $target;
                $context['runner']['os'] = str_starts_with($target['target'], 'macos') ? 'macOS' : 'Windows';
                $context['steps'] = ['media' => ['outputs' => ['cache-hit' => '']], 'build' => ['outcome' => 'success']];
                foreach ($secretSteps as $step) {
                    self::assertSame($released && $context['runner']['os'] === 'macOS', self::runs($step, $context, $desktop), $label);
                }
                foreach ($cacheSteps as $step) {
                    $saves = str_contains($step['uses'], '/save@');
                    self::assertSame(!$released && !($saves && $label === 'pull request'), self::runs($step, $context, $desktop), $label . ' ' . $step['name']);
                }
                $offered = array_filter($uploads, static fn(array $step): bool => self::runs($step, $context, $desktop));
                self::assertCount($label === 'pull request' ? 0 : ($context['runner']['os'] === 'macOS' ? 1 : 2), $offered, $label);
            }
        }
        foreach ($workflow['jobs'] as $name => $job) {
            self::assertFalse(self::condition($job['if'], self::context(self::FORGEJO)), $name);
        }
    }

    public function testTheAndroidSigningKeyStaysInTheOneStepThatSignsAndAwayFromGradle(): void
    {
        $holders = [];
        $caches = [];
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            foreach ($document['jobs'] ?? [] as $name => $job) {
                $where = $path . ' ' . $name;
                $steps = $job['steps'] ?? [];
                $source = Yaml::dump($job, 8);
                if (str_contains($source, 'gradlew')) {
                    self::assertStringNotContainsString('ANDROID_RELEASE_', $source, $where . ' runs Gradle and names a secret of the signing key');
                    self::assertArrayNotHasKey('environment', $job, $where . ' runs Gradle and can read an environment\'s secrets');
                }
                foreach ($steps as $step) {
                    if (str_contains(Yaml::dump($step, 8), 'ANDROID_RELEASE_')) {
                        $holders[] = $where . ' ' . $step['name'];
                    }
                    if ($path === '.github/workflows/android-release.yml' && str_contains($step['uses'] ?? '', 'cache')) {
                        $caches[] = $where . ' ' . $step['uses'];
                    }
                }
                unset($job['steps']);
                self::assertStringNotContainsString('ANDROID_RELEASE_', Yaml::dump($job, 8), $where . ' gives the signing key to every step');
            }
            self::assertStringNotContainsString('ANDROID_RELEASE_', Yaml::dump($document['env'] ?? [], 8), $path);
        }
        self::assertSame(['.github/workflows/android-release.yml sign Sign the APK'], $holders);
        self::assertSame([], $caches, 'A release restores no cache, because runs on other branches write to it.');

        $workflow = $this->workflow('android-release.yml');
        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        ['build' => $build, 'sign' => $sign] = $workflow['jobs'];
        self::assertArrayNotHasKey('permissions', $build);
        self::assertSame(['contents' => 'write'], $sign['permissions']);
        self::assertSame('android-release', $sign['environment']);
        self::assertSame('build', $sign['needs']);
        foreach ([$build, $sign] as $job) {
            self::assertFalse(self::condition($job['if'], self::context(self::FORGEJO)));
            self::assertFalse($this->step($job, 'Checkout')['with']['persist-credentials'], 'The checkout leaves no token behind.');
        }
    }

    public function testAnAndroidTagStartsOnlyTheAndroidRelease(): void
    {
        self::assertSame(['push' => ['tags' => ['android-v*']]], $this->workflow('android-release.yml')['on'], 'A run on a branch could not reach the key.');
        foreach (self::documents(dirname(__DIR__, 5)) as $path => ['document' => $document]) {
            $push = $document['on']['push'] ?? [];
            // Without a filter for branches or tags a workflow runs for every tag.
            $unfiltered = array_key_exists('push', $document['on'] ?? []) && !isset($push['branches']);
            $tags = $push['tags'] ?? ($unfiltered ? ['*'] : []);
            $starts = array_any($tags, static fn(string $pattern): bool => fnmatch($pattern, 'android-v1.0.0'));
            self::assertSame($path === '.github/workflows/android-release.yml', $starts, $path);
        }
    }

    public function testTheAndroidVersionCodeGrowsWithTheTag(): void
    {
        $read = function (string $tag): ?array {
            $environment = $this->directory . '/version-environment';
            new Filesystem()->dumpFile($environment, '');
            $process = new Process(
                ['/bin/bash', '-e', '-c', $this->step($this->workflow('android-release.yml')['jobs']['build'], 'Read the version from the tag')['run']],
                $this->directory,
                ['GITHUB_REF_NAME' => $tag, 'GITHUB_ENV' => $environment],
            );
            return $process->run() === 0 ? parse_ini_file($environment, scanner_mode: INI_SCANNER_RAW) : null;
        };

        $codes = [];
        foreach (['0.0.1-beta.1', '0.1.0-beta.1', '0.1.0-beta.2', '0.1.0-beta.98', '0.1.0', '0.1.1', '0.1.10', '0.2.0-beta.1', '0.10.0', '1.0.0-beta.1', '1.0.0', '1.99.99', '999.99.99'] as $version) {
            $given = $read('android-v' . $version);
            self::assertSame($version, $given['VERSION'] ?? null);
            $codes[] = (int) $given['VERSION_CODE'];
        }
        $growing = array_unique($codes);
        sort($growing);
        self::assertSame($growing, $codes);
        self::assertGreaterThan(1, $codes[0], 'A build without a tag has the code 1.');
        self::assertLessThanOrEqual(2_100_000_000, array_last($codes), 'The highest code that Google Play accepts.');

        foreach (['1.0', '1.0.0.0', '01.0.0', '1.00.0', '1.100.0', '1.0.100', '1.0.0-beta', '1.0.0-beta.0', '1.0.0-beta.99', '1.0.0-rc.1', '1.0.0+1', '1.0.0 '] as $version) {
            self::assertNull($read('android-v' . $version), $version);
        }
    }

    /**
     * @param array<string, string> $changes what differs from a release with the recorded key
     * @param string|null $file the released APK, or null when nothing may be released, a draft included
     * @param list<string> $has arguments of `gh release create`
     * @param list<string> $lacks
     */
    #[DataProvider('androidKeyProvider')]
    public function testAnAndroidReleaseIsPublicOnlyWithTheRecordedKey(string $tag, array $changes, bool $succeeds, ?string $file, array $has, array $lacks): void
    {
        $result = $this->signAndroidRelease($tag, ...$changes);
        self::assertSame($succeeds, $result['succeeds'], $result['output']);
        if ($file === null) {
            self::assertNull($result['release']);
            return;
        }
        $release = $result['release'] ?? self::fail('There is no release.');
        self::assertSame($tag, $release[0]);
        self::assertContains('assets/' . $file, $release);
        foreach ($has as $argument) {
            self::assertContains($argument, $release);
        }
        foreach ($lacks as $argument) {
            self::assertNotContains($argument, $release);
        }
        self::assertSame('the built APK, signed', file_get_contents($this->directory . '/android/assets/' . $file));
        if ($succeeds) {
            self::assertSame(hash('sha256', 'the built APK, signed') . '  ' . $file . "\n", file_get_contents($this->directory . '/android/assets/SHA256SUMS.txt'));
        }
        self::assertFileDoesNotExist($this->directory . '/release.p12', 'The key outlives the step.');
    }

    /** @return iterable<string, array{string, array<string, string>, bool, ?string, list<string>, list<string>}> */
    public static function androidKeyProvider(): iterable
    {
        $draft = ['--draft', '--verify-tag'];
        yield 'the recorded key' => ['android-v1.2.3', [], true, 'baander-android-1.2.3.apk', ['--verify-tag', '--latest=false', 'assets/SHA256SUMS.txt'], ['--draft', '--prerelease']];
        yield 'the recorded key and a beta' => ['android-v1.2.3-beta.4', [], true, 'baander-android-1.2.3-beta.4.apk', ['--verify-tag', '--latest=false', '--prerelease'], ['--draft']];
        yield 'an apksigner before version 37' => ['android-v1.2.3', ['signerName' => 'Signer #1'], true, 'baander-android-1.2.3.apk', [], ['--draft']];
        yield 'another key' => ['android-v1.2.3', ['recorded' => implode(':', array_fill(0, 32, 'CD'))], false, 'baander-android-1.2.3-another-key.apk', $draft, ['--latest=false']];
        yield 'no recorded key yet' => ['android-v1.2.3', ['recorded' => 'NO RELEASE KEY YET'], false, 'baander-android-1.2.3-another-key.apk', $draft, ['--latest=false']];
        yield 'a secret without a value' => ['android-v1.2.3', ['key' => ''], false, null, [], []];
        yield 'a key without its password' => ['android-v1.2.3', ['password' => ''], false, null, [], []];
        yield 'an APK that is not the one the build measured' => ['android-v1.2.3', ['received' => 'another APK'], false, null, [], []];
        yield 'a build that measured nothing' => ['android-v1.2.3', ['measured' => ''], false, null, [], []];
        yield 'a tag that has moved since the build' => ['android-v1.2.3', ['tagged' => str_repeat('d', 40)], false, null, [], []];
    }

    public function testApksignerRunsOnlyWithTheMeasuredApkAndTheWholeKey(): void
    {
        self::assertSame(['sign', 'verify'], $this->signAndroidRelease('android-v1.2.3')['signer']);
        foreach ([['received' => 'another APK'], ['measured' => ''], ['key' => ''], ['password' => '']] as $changes) {
            self::assertSame([], $this->signAndroidRelease('android-v1.2.3', ...$changes)['signer'], (string) key($changes));
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4?: string}> */
    public static function failedQualificationProvider(): iterable
    {
        foreach (['GitHub' => self::GITHUB, 'Forgejo' => self::FORGEJO] as $forge => $server) {
            foreach (self::qualificationCommands() as $name => $case) {
                if ($name === 'registry') {
                    foreach (['release', 'sanitize'] as $mode) {
                        yield $forge . ' ' . $name . ' ' . $mode => [$server, ...$case, $mode];
                    }
                    continue;
                }
                yield $forge . ' ' . $name => [$server, ...$case];
            }
        }
    }

    /** @return array<string, array{string, string, string}> */
    private static function qualificationCommands(): array
    {
        return [
            'PHPStan' => ['static-checks', 'PHPStan', './vendor/bin/phpstan analyse'],
            'specification drift' => ['static-checks', 'OpenAPI drift', 'app:export-openapi-spec --env=test --no-debug --check'],
            'client drift' => ['frontend-quality', 'Web checks', 'yarn generate:check'],
            'Deptrac' => ['static-checks', 'Deptrac', 'vendor/bin/deptrac analyse'],
            'backend unit' => ['backend-shard', 'PHPUnit with coverage', 'php scripts/test.php run backend '],
            'JavaScript dependencies' => ['static-checks', 'Dependency checks', 'composer check:js-dependencies:local'],
            'PHP dependencies' => ['static-checks', 'Dependency checks', 'composer run-script --timeout=720 check:php-dependencies:local'],
            'PHP tooling format' => ['tooling-regressions', 'PHP tooling regressions', 'composer check:tooling-format'],
            'PHP tooling unit' => ['tooling-regressions', 'PHP tooling regressions', '--exclude-group registry-python-subject'],
            'Python-free tooling' => ['tooling-runner-image', 'Python-free workflow contracts', '--exclude-group registry-python-subject'],
            'PHP tooling subject' => ['tooling-regressions', 'PHP tooling regressions', '--group registry-python-subject'],
            'PHP tooling static' => ['tooling-regressions', 'PHP tooling regressions', 'php vendor/bin/phpstan analyse --configuration phpstan-tooling.neon'],
            'backend isolation' => ['backend-runtime', 'Backend stack isolation', 'php scripts/test.php run backend-stack-isolation'],
            'Messenger without Swoole' => ['backend-runtime', 'Messenger without Swoole', 'php scripts/test.php run backend '],
            'coverage integrity' => ['quality-gate', 'Extract coverage metrics', 'php scripts/validate-backend-coverage.php'],
            'web unit' => ['frontend-quality', 'Web checks', 'yarn test:coverage'],
            'browser auth' => ['frontend-quality', 'Native browser authentication transport', 'yarn test:browser-auth'],
            'browser audio' => ['frontend-quality', 'Native browser audio graph', 'yarn test:audio-graph'],
            'browser debug' => ['frontend-quality', 'Store isolation and debugger browser workflow', 'yarn test:store-debug'],
            'embedded typecheck' => ['frontend-quality', 'Embedded player checks', 'corepack yarn typecheck'],
            'embedded unit' => ['frontend-quality', 'Embedded player checks', 'corepack yarn test'],
            'design token build' => ['frontend-quality', 'Web design token checks', 'node build.mjs --check'],
            'design token unit' => ['frontend-quality', 'Web design token checks', 'node --test tests/*.test.mjs'],
            'DSP regeneration' => ['frontend-quality', 'DSP regeneration script', 'node --test packages/dsp/tests/build-wasm.test.ts'],
            'push notifications' => ['frontend-quality', 'Push notifications in Chromium, Firefox and WebKit', 'yarn test:push'],
            'typography' => ['frontend-quality', 'Typography in Chromium, Firefox and WebKit', 'yarn test:typography'],
            'DSP' => ['dsp-quality', 'Build and qualify analysis modules', 'php scripts/test.php run dsp-analysis'],
            'registry' => ['registry-quality', 'Build and qualify registry', 'php scripts/test.php run registry '],
            'registry thread' => ['registry-thread-quality', 'Build and qualify registry threads', 'php scripts/test.php run registry thread'],
            'registry container' => ['registry-container-quality', 'Build and qualify registry containers', 'php scripts/test.php run registry-container'],
            'registry backup' => ['registry-backup-quality', 'Qualify encrypted registry backup and recovery', 'php scripts/test.php run registry-backup'],
            'registry fuzz' => ['registry-fuzz-quality', 'Fuzz registry parser and registration validation', 'php scripts/test.php run registry fuzz'],
            'registry static' => ['registry-static-quality', 'Analyze registry and verify direct dependency licenses', 'php scripts/test.php run registry-static'],
        ];
    }

    /**
     * Runs the scripts of the job that signs the Android client, until one fails, with an `apksigner` and a
     * `gh` that write down how they are called.
     *
     * @return array{succeeds: bool, output: string, signer: list<string>, release: ?list<string>}
     */
    private function signAndroidRelease(
        string $tag,
        string $key = 'the key store',
        string $password = 'the password',
        ?string $recorded = null,
        string $received = 'the built APK',
        ?string $measured = null,
        ?string $tagged = null,
        string $signerName = 'V3.0 Signer:',
    ): array {
        $files = new Filesystem();
        $files->remove([$this->directory . '/android', $this->directory . '/calls']);
        $files->mkdir($this->directory . '/calls');
        $files->dumpFile($this->directory . '/unsigned/app-release-unsigned.apk', $received);
        $files->dumpFile($this->directory . '/android/ui/android/packaging/release-certificate.txt', ($recorded ?? implode(':', array_fill(0, 32, 'AB'))) . "\n");
        $files->dumpFile($this->directory . '/outputs', '');
        $tool = $this->directory . '/sdk/build-tools/37.0.0/apksigner';
        $files->dumpFile($tool, <<<'SH'
            #!/bin/bash
            echo "$1" >> "$CALLS/signer"
            if [ "$1" = verify ]; then
                printf '%s certificate DN: CN=Baander\n' "$SIGNER"
                printf '%s certificate SHA-256 digest: %s\n' "$SIGNER" "$(printf 'ab%.0s' {1..32})"
                exit
            fi
            while [ $# -gt 0 ]; do
                case "$1" in --ks) keystore=$2;; --ks-pass) password=${2#env:};; --in) in=$2;; --out) out=$2;; esac
                shift
            done
            [ "$(cat "$keystore")" = 'the key store' ] && [ "${!password}" = 'the password' ] && [ "$(stat -c %a "$keystore")" = 600 ] || exit 1
            printf '%s, signed' "$(cat "$in")" > "$out"
            SH);
        $files->dumpFile($this->directory . '/sdk/build-tools/9.0.0/apksigner', "#!/bin/bash\nexit 1\n");
        $files->dumpFile($this->directory . '/tools/gh', <<<'SH'
            #!/bin/bash
            case "$1 $2" in
                "api repos/baander-app/baander/commits/tags/$GITHUB_REF_NAME") echo "$TAGGED";;
                'release create') shift 2; printf '%s\0' "$@" > "$CALLS/release";;
                *) echo "unexpected: gh $*" >&2; exit 1;;
            esac
            SH);
        $files->chmod([$tool, $this->directory . '/sdk/build-tools/9.0.0/apksigner', $this->directory . '/tools/gh'], 0755);

        $sha = str_repeat('c', 40);
        $context = self::context(self::GITHUB);
        $context['needs']['build']['outputs']['sha256'] = $measured ?? hash('sha256', 'the built APK');
        $context['secrets']['ANDROID_RELEASE_KEYSTORE'] = base64_encode($key);
        $context['secrets']['ANDROID_RELEASE_KEYSTORE_PASSWORD'] = $password;
        $output = '';
        foreach ($this->workflow('android-release.yml')['jobs']['sign']['steps'] as $step) {
            if (!isset($step['run'])) {
                continue;
            }
            $process = new Process(['/bin/bash', '-e', '-c', $step['run']], $this->directory . '/android', [
                ...array_map(static fn(mixed $value): string => self::text(self::interpolate($value, $context)), $step['env'] ?? []),
                'ANDROID_HOME' => $this->directory . '/sdk',
                'CALLS' => $this->directory . '/calls',
                'GITHUB_OUTPUT' => $this->directory . '/outputs',
                'GITHUB_REF_NAME' => $tag,
                'GITHUB_REPOSITORY' => self::REPOSITORY,
                'GITHUB_SERVER_URL' => self::GITHUB,
                'GITHUB_SHA' => $sha,
                'PATH' => $this->directory . '/tools:' . getenv('PATH'),
                'RUNNER_TEMP' => $this->directory,
                'SIGNER' => $signerName,
                'TAGGED' => $tagged ?? $sha,
            ]);
            $succeeds = $process->run() === 0;
            $output .= $process->getOutput() . $process->getErrorOutput();
            if (!$succeeds) {
                break;
            }
            if (isset($step['id'])) {
                $context['steps'][$step['id']]['outputs'] = parse_ini_file($this->directory . '/outputs', scanner_mode: INI_SCANNER_RAW);
            }
        }
        $signer = $this->directory . '/calls/signer';
        $release = $this->directory . '/calls/release';
        return [
            'succeeds' => $succeeds ?? self::fail('The job runs no script.'),
            'output' => $output,
            'signer' => is_file($signer) ? file($signer, FILE_IGNORE_NEW_LINES) : [],
            'release' => is_file($release) ? file_get_contents($release) |> (static fn(string $arguments): array => explode("\0", $arguments, -1)) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function workflow(string $name): array
    {
        return Yaml::parseFile(dirname(__DIR__, 5) . '/.github/workflows/' . $name);
    }

    /** @param array<string, mixed> $job
     *  @return array<string, mixed>
     */
    private function step(array $job, string $name): array
    {
        foreach ($job['steps'] as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }
        self::fail('Missing workflow step: ' . $name);
    }

    private function checkout(string $script, string $remote, string $sha, string $server, string $workspace, ?string $mergeSha = null): Process
    {
        return new Process(
            ['/bin/bash', '-e', '-c', self::interpolate($script, self::checkoutContext($remote, $sha, $server, $mergeSha))],
            $workspace,
            ['GIT_TOKEN' => 'local-test-token', 'GITHUB_SERVER_URL' => $server, 'HOME' => $this->home(), 'GIT_CONFIG_NOSYSTEM' => '1'],
        );
    }

    /** A throwaway home directory, so the checkout's global git configuration never reaches the developer's own. */
    private function home(): string
    {
        $home = $this->directory . '/home';
        new Filesystem()->mkdir($home);
        return $home;
    }

    /** @return array<string, mixed> */
    private static function checkoutContext(string $remote, string $sha, string $server, ?string $mergeSha = null): array
    {
        $context = self::context($server, $mergeSha === null ? 'push' : 'pull_request');
        $context['github']['event']['repository']['clone_url'] = escapeshellarg($remote);
        $context['github']['sha'] = $mergeSha ?? $sha;
        if ($mergeSha !== null) {
            $context['github']['event']['pull_request']['head']['sha'] = $sha;
        }
        return $context;
    }

    /**
     * Expression contexts for one forge and event. A pull request comes from this repository
     * unless a head repository is given.
     *
     * @param array<string, mixed> $matrix
     * @return array<string, mixed>
     */
    private static function context(string $server, string $event = 'push', ?string $headRepository = null, array $matrix = []): array
    {
        $payload = ['repository' => ['clone_url' => $server . '/' . self::REPOSITORY . '.git']];
        if ($event === 'pull_request') {
            $payload['number'] = 7;
            $payload['pull_request'] = ['head' => ['sha' => str_repeat('b', 40), 'repo' => ['full_name' => $headRepository ?? self::REPOSITORY]]];
        }
        return [
            'github' => [
                'server_url' => $server,
                'event_name' => $event,
                'ref' => $event === 'pull_request' ? 'refs/pull/7/merge' : 'refs/heads/master',
                'repository' => self::REPOSITORY,
                'actor' => 'baander-ci',
                'sha' => str_repeat('c', 40),
                'run_id' => '101',
                'run_attempt' => '1',
                'token' => 'local-test-token',
                'event' => $payload,
            ],
            'vars' => ['REGISTRY_URL' => 'registry.baander.app', 'REGISTRY_OWNER' => 'baander'],
            'secrets' => ['GITHUB_TOKEN' => 'local-test-token', 'REGISTRY_TOKEN' => 'registry-token'],
            'matrix' => $matrix,
            'runner' => ['temp' => '/tmp'],
            'env' => [],
            'inputs' => [],
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function withDockerHub(array $context, array $job, string $token = 'dockerhub-token'): array
    {
        $context['secrets']['DOCKERHUB_TOKEN'] = $token;
        $context['secrets']['DOCKERHUB_USERNAME'] = 'baander';
        $context['env'] = array_map(static fn(mixed $value): string => self::text(self::interpolate($value, $context)), $job['env'] ?? []);
        return $context;
    }

    public function testCacheExportingBuildsUseAContainerBuilderPreparedOnBothForges(): void
    {
        $builds = 0;
        foreach (self::GATE_WORKFLOWS as $file) {
            foreach ($this->workflow($file)['jobs'] as $jobName => $job) {
                $names = array_column($job['steps'], 'name');
                foreach ($job['steps'] as $index => $step) {
                    $run = $step['run'] ?? '';
                    if (!str_contains($run, 'build-application.php') || preg_match('~--cache-(?:to|from)\b~', $run) !== 1) {
                        continue;
                    }
                    ++$builds;
                    self::assertStringContainsString('--builder "$CI_BUILDER"', $run, $file . ' ' . $jobName . ' ' . $step['name']);
                    $prepare = array_search('Prepare BuildKit container builder', $names, true);
                    self::assertIsInt($prepare, $file . ' ' . $jobName);
                    self::assertLessThan($index, $prepare, $file . ' ' . $jobName . ' ' . $step['name']);
                }
            }
        }
        self::assertSame(2, $builds);

        $gate = $this->workflow('ci.yaml')['jobs']['build'];
        // The job name keeps one job's always() removal off another job's builder on a shared daemon.
        self::assertSame('baander-ci-${{ github.run_id }}-${{ github.run_attempt }}-build', $gate['env']['CI_BUILDER']);
        $prepare = $this->step($gate, 'Prepare BuildKit container builder');
        $remove = $this->step($gate, 'Remove BuildKit container builder');
        self::assertSame('always()', $remove['if']);
        self::assertSame('Remove BuildKit container builder', array_last($gate['steps'])['name']);
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            foreach ([self::context($server), self::context($server, 'pull_request'), self::context($server, 'pull_request', self::FORK)] as $context) {
                self::assertTrue(self::runs($prepare, $context, $gate), $server);
            }
        }
        self::assertNull(self::writeKind($prepare));

        $tools = $this->directory . '/tools-builder';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/docker', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$CALL_LOG\"\n[ \"\$2\" != rm ] || exit 1\n");
        chmod($tools . '/docker', 0755);
        $log = $this->directory . '/builder-calls';
        $environment = [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $log,
            'CI_BUILDER' => 'baander-ci-101-1',
        ];
        foreach ([$prepare, $remove] as $step) {
            new Process(['/bin/sh', '-e', '-c', self::interpolate($step['run'], self::context(self::GITHUB))], $this->directory, $environment)->mustRun();
        }
        $calls = file($log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($calls);
        self::assertMatchesRegularExpression(
            '~^buildx create --name baander-ci-101-1 --driver docker-container --driver-opt image=moby/buildkit:v\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$~',
            $calls[0] ?? '',
        );
        self::assertSame(['buildx rm baander-ci-101-1'], array_slice($calls, 1));
    }

    #[TestWith(['build', 2, 'image-builds-'])]
    #[TestWith(['production-image', 3, 'production-image-builds-'])]
    public function testImageBuildLogsReachTheBuildEvidenceOnBothForges(string $jobName, int $images, string $artifact): void
    {
        $job = $this->workflow('ci.yaml')['jobs'][$jobName];
        $builds = array_filter($job['steps'], static fn(array $step): bool => str_contains($step['run'] ?? '', 'build-application.php'));
        self::assertCount($images, $builds);
        $logs = [];
        foreach ($builds as $step) {
            self::assertSame(1, preg_match('~--log (var/test-runs/image-builds/\S+\.log)\s*$~', $step['run'], $log), $step['name']);
            $logs[] = $log[1];
        }
        self::assertSame(array_unique($logs), $logs);
        foreach (['GitHub', 'Forgejo'] as $forge) {
            $upload = $this->step($job, 'Preserve image build logs on ' . $forge);
            self::assertStringStartsWith('always() && ', $upload['if']);
            self::assertSame('var/test-runs/image-builds/', $upload['with']['path']);
            self::assertSame($artifact . '${{ github.run_id }}-${{ github.run_attempt }}', $upload['with']['name']);
        }
    }

    public function testForgejoDownloadCompositeWrapsThePinnedForkOfDownloadArtifact(): void
    {
        $root = dirname(__DIR__, 5);
        $path = '.github/actions/forgejo-download-artifact/action.yml';
        $action = Yaml::parseFile($root . '/' . $path);
        self::assertSame([], self::treeViolations([$path => ['source' => (string) file_get_contents($root . '/' . $path), 'document' => $action]]));
        self::assertSame('composite', $action['runs']['using']);
        self::assertCount(1, $action['runs']['steps']);
        self::assertMatchesRegularExpression('~^https://code\.forgejo\.org/forgejo/download-artifact@[0-9a-f]{40}$~', $action['runs']['steps'][0]['uses']);
        self::assertSame(['name', 'pattern', 'path'], array_keys($action['inputs']));
        foreach (array_keys($action['inputs']) as $input) {
            self::assertSame('${{ inputs.' . $input . ' }}', $action['runs']['steps'][0]['with'][$input]);
        }
    }

    public function testTheBuildJobHandsItsImagesToEveryCheckJob(): void
    {
        $workflow = $this->workflow('ci.yaml');
        $build = $workflow['jobs']['build'];
        $gate = $workflow['jobs']['static-checks'];
        // An attempt never finds an earlier attempt's image under its own tag; a job re-run
        // alone reads the tag of the attempt that built its image from the build output.
        self::assertSame('baander-ci:${{ github.run_id }}-${{ github.run_attempt }}', $workflow['env']['CI_IMAGE']);
        foreach ($workflow['jobs'] as $jobName => $job) {
            if (!in_array($jobName, ['build', 'production-image'], true) && str_contains(Yaml::dump($job['steps'], 99), 'CI_IMAGE')) {
                self::assertSame('${{ needs.build.outputs.image }}', $job['env']['CI_IMAGE'] ?? null, $jobName);
            }
        }
        self::assertSame([
            'image' => '${{ steps.images.outputs.image }}',
            'postgres-image' => '${{ steps.postgres.outputs.reference }}',
            'backend-seed' => '${{ steps.backend-run.outputs.seed }}',
            'backend-run-id' => '${{ steps.backend-run.outputs.id }}',
        ], $build['outputs']);
        self::assertSame('images', $this->step($build, 'Pack the CI images')['id']);
        self::assertSame('postgres', $this->step($build, 'Resolve PostgreSQL image')['id']);
        self::assertSame('backend-run', $this->step($build, "Choose the backend run's seed and id")['id']);
        $needsBuild = array_keys(array_filter($workflow['jobs'], static fn(array $job): bool => in_array('build', (array) ($job['needs'] ?? []), true)));
        self::assertSame([...self::IMAGE_CONSUMERS, 'cleanup'], $needsBuild, 'A job that tests the images is an image consumer, which build-and-push waits for');
        self::assertIsInt($build['timeout-minutes']);
        self::assertSame(['build'], $gate['needs']);
        self::assertSame('${{ needs.build.outputs.image }}', $gate['env']['CI_IMAGE']);
        self::assertStringNotContainsString('build-application.php', Yaml::dump($gate, 99));

        $pack = $this->step($build, 'Pack the CI images')['run'];
        self::assertStringContainsString('set -o pipefail', $pack);
        self::assertStringContainsString('docker save "$CI_IMAGE" "${CI_IMAGE}-worker" | zstd', $pack);
        self::assertStringContainsString('-o /tmp/ci-images/ci-images.tar.zst', $pack);
        $names = array_column($build['steps'], 'name');
        self::assertGreaterThan(array_search('Build production worker image', $names, true), array_search('Pack the CI images', $names, true));

        $githubUpload = $this->step($build, 'Upload the CI images on GitHub');
        $forgejoUpload = $this->step($build, 'Upload the CI images on Forgejo');
        self::assertSame(self::UPLOAD_ARTIFACT, $githubUpload['uses']);
        self::assertSame(self::FORGEJO_UPLOAD_ARTIFACT, $forgejoUpload['uses']);
        self::assertSame('/tmp/ci-images/ci-images.tar.zst', $githubUpload['with']['path']);
        self::assertSame($githubUpload['with']['path'], $forgejoUpload['with']['path']);
        // Without archive the file's own name is the artifact name.
        self::assertFalse($githubUpload['with']['archive']);
        self::assertSame(basename($githubUpload['with']['path']), $githubUpload['with']['name']);
        self::assertSame(0, $forgejoUpload['with']['compression-level']);
        foreach ([$githubUpload, $forgejoUpload] as $upload) {
            self::assertTrue($upload['with']['overwrite'], $upload['name']);
            self::assertSame(1, $upload['with']['retention-days'], $upload['name']);
            self::assertSame('error', $upload['with']['if-no-files-found'], $upload['name']);
        }

        $look = $this->step($gate, 'Look for the CI images on this daemon');
        $githubDownload = $this->step($gate, 'Download the CI images on GitHub');
        $forgejoDownload = $this->step($gate, 'Download the CI images on Forgejo');
        self::assertMatchesRegularExpression('~^actions/download-artifact@[0-9a-f]{40}$~', $githubDownload['uses']);
        self::assertSame('./.github/actions/forgejo-download-artifact', $forgejoDownload['uses']);
        self::assertSame($githubUpload['with']['name'], $githubDownload['with']['name']);
        self::assertSame($forgejoUpload['with']['name'], $forgejoDownload['with']['name']);
        $load = $this->step($gate, 'Load the CI images');
        self::assertStringContainsString('zstd -d -c ' . $githubDownload['with']['path'] . '/' . basename($githubUpload['with']['path']) . ' | docker load', $load['run']);
        self::assertSame($githubDownload['with']['path'], $forgejoDownload['with']['path']);
        foreach ([self::GITHUB => [$githubDownload, $forgejoDownload], self::FORGEJO => [$forgejoDownload, $githubDownload]] as $server => [$own, $other]) {
            foreach (['false' => true, 'true' => false] as $present => $receives) {
                $context = self::context($server) + ['steps' => ['local-images' => ['outputs' => ['present' => $present]]]];
                self::assertSame($receives, self::runs($own, $context), $server . ' ' . $present);
                self::assertFalse(self::runs($other, $context), $server . ' ' . $present);
                self::assertSame($receives, self::runs($load, $context), $server . ' ' . $present);
            }
        }
        $report = $this->step($gate, 'Report a missing image archive');
        self::assertStringStartsWith('failure() && ', $report['if']);
        self::assertStringContainsString('Re-run all jobs', $report['run']);

        $tools = $this->directory . '/tools-receive';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/docker', "#!/bin/sh\nexit \"\$IMAGES_MISSING\"\n");
        chmod($tools . '/docker', 0755);
        foreach (['0' => 'present=true', '1' => 'present=false'] as $missing => $output) {
            $file = $this->directory . '/receive-output-' . $missing;
            new Process(['/bin/sh', '-e', '-c', $look['run']], $this->directory, ['PATH' => $tools . ':' . getenv('PATH'), 'IMAGES_MISSING' => (string) $missing, 'GITHUB_OUTPUT' => $file, 'CI_IMAGE' => 'baander-ci:101'])->mustRun();
            self::assertSame([$output], file($file, FILE_IGNORE_NEW_LINES));
        }

        // Every check runs only after the images are confirmed, also those that run after a failed check.
        $steps = $gate['steps'];
        $names = array_column($steps, 'name');
        $confirm = array_search('Confirm the CI images', $names, true);
        $loadPosition = array_search('Load the CI images', $names, true);
        self::assertIsInt($confirm);
        self::assertIsInt($loadPosition);
        self::assertSame('images', $steps[$confirm]['id']);
        self::assertArrayNotHasKey('if', $steps[$confirm]);
        self::assertGreaterThan($loadPosition, $confirm);
        foreach (array_slice($steps, $confirm + 1) as $step) {
            if (str_contains((string) ($step['if'] ?? ''), 'cancelled()')) {
                self::assertSame(self::UNLESS_CANCELLED_WITH_IMAGES, $step['if'], $step['name']);
            }
        }
    }

    public function testBuildAndPushPublishesOnlyTheImageTheProductionJobVerified(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $producer = $jobs['production-image'];
        $publisher = $jobs['build-and-push'];
        self::assertSame([
            'image' => '${{ steps.production.outputs.image }}',
            'image-id' => '${{ steps.production.outputs.id }}',
            'worker-image' => '${{ steps.production.outputs.worker-image }}',
            'worker-image-id' => '${{ steps.production.outputs.worker-image-id }}',
            'operator-image' => '${{ steps.production.outputs.operator-image }}',
            'operator-image-id' => '${{ steps.production.outputs.operator-image-id }}',
        ], $producer['outputs']);
        self::assertSame([
            'PRODUCTION_IMAGE' => '${{ needs.production-image.outputs.image }}',
            'PRODUCTION_IMAGE_ID' => '${{ needs.production-image.outputs.image-id }}',
            'PRODUCTION_WORKER_IMAGE' => '${{ needs.production-image.outputs.worker-image }}',
            'PRODUCTION_WORKER_IMAGE_ID' => '${{ needs.production-image.outputs.worker-image-id }}',
            'PRODUCTION_OPERATOR_IMAGE' => '${{ needs.production-image.outputs.operator-image }}',
            'PRODUCTION_OPERATOR_IMAGE_ID' => '${{ needs.production-image.outputs.operator-image-id }}',
            'PRODUCTION_IMAGE_ARM64' => '${{ needs.production-image-arm64.outputs.image }}',
            'PRODUCTION_WORKER_IMAGE_ARM64' => '${{ needs.production-image-arm64.outputs.worker-image }}',
            'PRODUCTION_OPERATOR_IMAGE_ARM64' => '${{ needs.production-image-arm64.outputs.operator-image }}',
            'PRODUCTION_ARCHIVE_ARM64_SHA256' => '${{ needs.production-image-arm64.outputs.archive-sha256 }}',
        ], $publisher['env']);

        $pack = $this->step($producer, 'Pack the production image');
        self::assertSame('production', $pack['id']);
        self::assertStringContainsString('set -o pipefail', $pack['run']);
        $inspect = strpos($pack['run'], 'docker image inspect');
        self::assertIsInt($inspect);
        self::assertLessThan(strpos($pack['run'], 'docker save "${CI_IMAGE}-production" "${CI_IMAGE}-worker-production" "${CI_IMAGE}-operator" | zstd'), $inspect, 'The recorded IDs are read before the archive is written');

        $githubUpload = $this->step($producer, 'Upload the production image on GitHub');
        $forgejoUpload = $this->step($producer, 'Upload the production image on Forgejo');
        self::assertSame(self::UPLOAD_ARTIFACT, $githubUpload['uses']);
        self::assertSame(self::FORGEJO_UPLOAD_ARTIFACT, $forgejoUpload['uses']);
        self::assertStringContainsString('-o ' . $githubUpload['with']['path'], $pack['run']);
        self::assertSame($githubUpload['with']['path'], $forgejoUpload['with']['path']);
        self::assertFalse($githubUpload['with']['archive']);
        self::assertSame(basename($githubUpload['with']['path']), $githubUpload['with']['name']);
        self::assertSame(0, $forgejoUpload['with']['compression-level']);
        foreach ([$githubUpload, $forgejoUpload] as $upload) {
            self::assertTrue($upload['with']['overwrite'], $upload['name']);
            self::assertSame(1, $upload['with']['retention-days'], $upload['name']);
            self::assertSame('error', $upload['with']['if-no-files-found'], $upload['name']);
        }

        $look = $this->step($publisher, 'Look for the production image on this daemon');
        $githubDownload = $this->step($publisher, 'Download the production image on GitHub');
        $forgejoDownload = $this->step($publisher, 'Download the production image on Forgejo');
        $load = $this->step($publisher, 'Load the production images');
        self::assertSame('local-production', $look['id']);
        self::assertSame($githubUpload['with']['name'], $githubDownload['with']['name']);
        self::assertSame($forgejoUpload['with']['name'], $forgejoDownload['with']['name']);
        self::assertSame($githubDownload['with']['path'], $forgejoDownload['with']['path']);
        self::assertStringContainsString('zstd -d -c ' . $githubDownload['with']['path'] . '/' . basename($githubUpload['with']['path']) . ' | docker load', $load['run']);
        foreach ([self::GITHUB => [$githubDownload, $forgejoDownload], self::FORGEJO => [$forgejoDownload, $githubDownload]] as $server => [$own, $other]) {
            foreach (['false' => true, 'true' => false] as $present => $receives) {
                $context = self::context($server) + ['steps' => ['local-production' => ['outputs' => ['present' => $present]]]];
                self::assertSame($receives, self::runs($own, $context), $server . ' ' . $present);
                self::assertFalse(self::runs($other, $context), $server . ' ' . $present);
                self::assertSame($receives, self::runs($load, $context), $server . ' ' . $present);
            }
        }
        $report = $this->step($publisher, 'Report a missing image archive');
        self::assertStringStartsWith('failure() && ', $report['if']);
        self::assertStringContainsString('Re-run all jobs', $report['run']);

        $confirm = $this->step($publisher, 'Confirm the production images');
        self::assertArrayNotHasKey('if', $confirm);
        $names = array_column($publisher['steps'], 'name');
        self::assertGreaterThan(array_search($load['name'], $names, true), array_search($confirm['name'], $names, true));
        foreach (['Push verified production image', 'Move latest to the verified production image'] as $push) {
            self::assertGreaterThan(array_search($confirm['name'], $names, true), array_search($push, $names, true), $push);
            self::assertStringContainsString('docker buildx imagetools create', $this->step($publisher, $push)['run'], $push);
            self::assertStringContainsString('docker tag "$PRODUCTION_IMAGE" ', $this->step($publisher, $push)['run'], $push);
        }
        $armDownload = $this->step($publisher, 'Download the production arm64 images on GitHub');
        self::assertSame('production-images-arm64.tar.zst', $armDownload['with']['name']);
        self::assertSame('/tmp/production-images-arm64', $armDownload['with']['path']);
        $armLoad = $this->step($publisher, 'Load the production arm64 images');
        self::assertStringContainsString('zstd -d -c /tmp/production-images-arm64/production-images-arm64.tar.zst | docker load', $armLoad['run']);
        self::assertSame('github.server_url == \'https://github.com\'', $armLoad['if']);
        $this->assertArmArchiveIsCompared($this->step($jobs['production-image-arm64'], 'Pack the production arm64 images')['run'], $armLoad['run']);
        self::assertStringNotContainsString('CI_IMAGE', Yaml::dump($publisher['steps'], 99));

        $tools = $this->directory . '/tools-production';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/docker', "#!/bin/sh\n[ -n \"\$LOCAL_ID\" ] || exit 1\necho \"\$LOCAL_ID\"\n");
        chmod($tools . '/docker', 0755);
        $verified = 'sha256:' . str_repeat('a', 64);
        $environment = [
            'PATH' => $tools . ':' . getenv('PATH'),
            'PRODUCTION_IMAGE' => 'baander-ci:101-1-production',
            'PRODUCTION_IMAGE_ID' => $verified,
            'PRODUCTION_WORKER_IMAGE' => 'baander-ci:101-1-worker-production',
            'PRODUCTION_WORKER_IMAGE_ID' => $verified,
            'PRODUCTION_OPERATOR_IMAGE' => 'baander-ci:101-1-operator',
            'PRODUCTION_OPERATOR_IMAGE_ID' => $verified,
        ];
        $other = 'sha256:' . str_repeat('f', 64);
        $cases = [[$verified, $verified, true], [$other, $verified, false], ['', $verified, false], ['', '', false]];
        foreach ($cases as $index => [$local, $expected, $matches]) {
            $file = $this->directory . '/production-output-' . $index;
            $variables = [...$environment, 'LOCAL_ID' => $local, 'PRODUCTION_IMAGE_ID' => $expected, 'PRODUCTION_WORKER_IMAGE_ID' => $expected, 'PRODUCTION_OPERATOR_IMAGE_ID' => $expected];
            new Process(['/bin/sh', '-e', '-c', $look['run']], $this->directory, [...$variables, 'GITHUB_OUTPUT' => $file])->mustRun();
            self::assertSame([$matches ? 'present=true' : 'present=false'], file($file, FILE_IGNORE_NEW_LINES), 'case ' . $index);
            self::assertSame($matches, new Process(['/bin/sh', '-e', '-c', $confirm['run']], $this->directory, $variables)->run() === 0, 'case ' . $index);
        }

        $untag = $this->step($publisher, 'Untag the published image on Forgejo');
        self::assertSame($untag, array_last($publisher['steps']));
        self::assertStringStartsWith('always() && ', $untag['if']);
        self::assertTrue(self::condition($untag['if'], self::context(self::FORGEJO)));
        self::assertFalse(self::condition($untag['if'], self::context(self::GITHUB)));
        foreach (['"$REGISTRY/$IMAGE_NAME:${{ github.sha }}"', '"$REGISTRY/$IMAGE_NAME:latest"'] as $tag) {
            self::assertStringContainsString($tag, $untag['run']);
        }
    }

    /** Runs the packing and the loading step with a Docker whose archive is what `save` was given. */
    private function assertArmArchiveIsCompared(string $pack, string $load): void
    {
        $tools = $this->directory . '/tools-arm64';
        $archives = $this->directory . '/archives-arm64';
        new Filesystem()->mkdir([$tools, $archives]);
        file_put_contents($tools . '/docker', "#!/bin/sh\nif [ \"$1\" = save ]; then echo \"$*\"; else cat > \"\$LOADED\"; fi\n");
        file_put_contents($tools . '/zstd', "#!/bin/sh\nfor last; do :; done\nif [ \"$1\" = -d ]; then cat \"\$last\"; else cat > \"\$last\"; fi\n");
        chmod($tools . '/docker', 0755);
        chmod($tools . '/zstd', 0755);
        $output = $this->directory . '/arm64-output';
        $loaded = $this->directory . '/arm64-loaded';
        $environment = ['PATH' => $tools . ':' . getenv('PATH'), 'GITHUB_OUTPUT' => $output, 'LOADED' => $loaded];
        $inScratch = static fn (string $run): string => str_replace(['/tmp/production-images-arm64', '${{ github.run_id }}-${{ github.run_attempt }}'], [$archives, '101-1'], $run);
        new Process(['bash', '-e', '-c', $inScratch($pack)], $this->directory, $environment)->mustRun();
        $outputs = parse_ini_file($output, scanner_mode: INI_SCANNER_RAW);
        self::assertIsArray($outputs);
        self::assertSame(['image', 'worker-image', 'operator-image', 'archive-sha256'], array_keys($outputs));
        $archive = $archives . '/production-images-arm64.tar.zst';
        $packed = (string) file_get_contents($archive);
        self::assertSame("save baander-arm64:101-1 baander-arm64:101-1-worker baander-arm64:101-1-operator\n", $packed);
        $runLoad = fn (string $sha256): int => new Process(['bash', '-e', '-c', $inScratch($load)], $this->directory, [...$environment, 'PRODUCTION_ARCHIVE_ARM64_SHA256' => $sha256])->run();

        self::assertNotSame(0, $runLoad(''));
        file_put_contents($archive, 'another archive');
        self::assertNotSame(0, $runLoad($outputs['archive-sha256']));
        self::assertFileDoesNotExist($loaded);
        file_put_contents($archive, $packed);
        self::assertSame(0, $runLoad($outputs['archive-sha256']));
        self::assertStringEqualsFile($loaded, $packed);
    }

    public function testEveryCiJobHasATimeout(): void
    {
        foreach ($this->workflow('ci.yaml')['jobs'] as $jobName => $job) {
            self::assertIsInt($job['timeout-minutes'] ?? null, $jobName);
        }
    }

    public function testEveryCheckJobPreparesAndReceivesTheImagesAlike(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $setup = static function (array $job): array {
            $names = array_column($job['steps'], 'name');
            return array_slice($job['steps'], 0, (int) array_search('Confirm the CI images', $names, true) + 1);
        };
        $reference = $setup($jobs['static-checks']);
        self::assertSame('Confirm the CI images', array_last($reference)['name']);
        $mergeReference = array_values(array_filter($reference, static fn(array $step): bool => !in_array($step['name'], self::MERGE_SKIPS, true)));
        $checks = [];
        foreach (self::IMAGE_CONSUMERS as $jobName) {
            $job = $jobs[$jobName];
            self::assertSame($jobName === 'quality-gate' ? $mergeReference : $reference, $setup($job), $jobName);
            self::assertSame(self::RUNS_ON, $job['runs-on'], $jobName);
            self::assertSame($jobs['static-checks']['env'], array_intersect_key($job['env'], $jobs['static-checks']['env']), $jobName);
            self::assertSame($jobs['static-checks']['container'], $job['container'], $jobName);
            self::assertIsInt($job['timeout-minutes'], $jobName);
            self::assertSame('read', $job['permissions']['contents'], $jobName);
            $own = array_slice(array_column($job['steps'], 'name'), count($setup($job)));
            if ($jobName !== 'quality-gate') {
                foreach (['GitHub', 'Forgejo'] as $forge) {
                    $upload = $this->step($job, 'Preserve ' . $jobName . ' evidence on ' . $forge);
                    self::assertStringStartsWith('always() && ', $upload['if']);
                    self::assertStringStartsWith($jobName . '-', $upload['with']['name']);
                    self::assertStringEndsWith('-${{ github.run_id }}-${{ github.run_attempt }}', $upload['with']['name']);
                }
                self::assertSame(['Preserve ' . $jobName . ' evidence on GitHub', 'Preserve ' . $jobName . ' evidence on Forgejo'], array_slice($own, -2), $jobName);
            }
            $own = array_values(array_filter($own, static fn(string $name): bool => !str_starts_with($name, 'Preserve ') && !str_starts_with($name, 'Hand ')));
            self::assertNotSame([], $own, $jobName);
            $checks = [...$checks, ...$own];
        }
        self::assertSame(array_unique($checks), $checks);
    }

    public function testBackendShardsRunEveryLaneOnceAndOnlyPassingShardsReachTheMerge(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $shard = $jobs['backend-shard'];
        $gate = $jobs['quality-gate'];
        self::assertFalse($shard['strategy']['fail-fast']);
        $step = $this->step($shard, 'PHPUnit with coverage');
        self::assertSame('${{ matrix.lanes }}', $step['env']['BAANDER_TEST_LANES']);
        self::assertSame(1, preg_match('~BAANDER_TEST_PROCESSES=(\d+)~', $step['run'], $processes));
        $lanes = [];
        foreach ($shard['strategy']['matrix']['include'] as $index => $entry) {
            self::assertSame($index + 1, $entry['shard']);
            $lanes = [...$lanes, ...explode(',', $entry['lanes'])];
        }
        self::assertSame(array_unique($lanes), $lanes);
        $expected = ['ordinary', 'native', ...array_map(static fn(int $index): string => 'stack-' . $index, range(1, (int) $processes[1]))];
        sort($lanes);
        sort($expected);
        self::assertSame($expected, $lanes);
        foreach (['BAANDER_TEST_RUN_ID="$BACKEND_RUN_ID"', '--random-seed "$BACKEND_SEED"', 'BAANDER_TEST_TIMEOUT=5400', '--coverage-text=coverage/report.txt', '--coverage-clover=coverage/clover.xml'] as $part) {
            self::assertStringContainsString($part, $step['run']);
        }
        self::assertSame('${{ needs.build.outputs.backend-seed }}', $shard['env']['BACKEND_SEED']);
        self::assertSame('${{ needs.build.outputs.backend-run-id }}', $shard['env']['BACKEND_RUN_ID']);

        $output = $this->directory . '/backend-run';
        new Process(['/bin/sh', '-e', '-c', $this->step($jobs['build'], "Choose the backend run's seed and id")['run']], $this->directory, ['GITHUB_OUTPUT' => $output])->mustRun();
        self::assertMatchesRegularExpression('~\Aseed=\d+\nid=[0-9a-f]{32}\n\z~', (string) file_get_contents($output));

        foreach (['GitHub', 'Forgejo'] as $forge) {
            $handoff = $this->step($shard, 'Hand the shard to the merge on ' . $forge);
            self::assertDoesNotMatchRegularExpression('~\b(?:always|cancelled|failure)\(\)~', $handoff['if']);
            self::assertTrue($handoff['with']['overwrite']);
            $download = $this->step($gate, 'Download the backend shards on ' . $forge);
            $pattern = $download['with']['pattern'];
            $evidence = $this->step($shard, 'Preserve backend-shard evidence on ' . $forge)['with']['name'];
            foreach ([1, 2, 3] as $index) {
                $context = self::context(self::GITHUB, matrix: ['shard' => $index]);
                self::assertTrue(fnmatch($pattern, self::interpolate($handoff['with']['name'], $context)), $forge);
                self::assertFalse(fnmatch($pattern, self::interpolate($evidence, $context)), $forge);
            }
            self::assertSame('var/backend-shards', $download['with']['path']);
            // The Docker transport snapshot holds the client's TLS key when the daemon is reached over TLS.
            $evidencePaths = explode("\n", trim($this->step($shard, 'Preserve backend-shard evidence on ' . $forge)['with']['path']));
            $verificationPaths = explode("\n", trim($this->step($gate, 'Preserve backend verification artifacts on ' . $forge)['with']['path']));
            self::assertContains('!var/backend-shard/*/transport', $evidencePaths, $forge);
            self::assertContains('!var/backend-merge/*/transport', $verificationPaths, $forge);
        }

        self::assertSame(['build', 'backend-shard'], $gate['needs']);
        self::assertSame(self::UNLESS_CANCELLED, $gate['if']);
        $names = array_column($gate['steps'], 'name');
        $require = $this->step($gate, 'Require every backend shard to pass');
        self::assertSame(self::UNLESS_CANCELLED, $require['if']);
        foreach (['success' => 0, 'failure' => 1, 'cancelled' => 1, 'skipped' => 1] as $result => $status) {
            $context = self::context(self::GITHUB) + ['needs' => ['backend-shard' => ['result' => $result]]];
            $process = new Process(['/bin/sh', '-e', '-c', self::interpolate($require['run'], $context)], $this->directory);
            self::assertSame($status, $process->run(), $result);
        }
        $merge = $this->step($gate, 'Merge the backend shards');
        self::assertStringContainsString('php scripts/merge-backend-shards.php', $merge['run']);
        self::assertArrayNotHasKey('if', $merge);
        $order = array_map(static fn(string $name): int => (int) array_search($name, $names, true), [
            'Confirm the CI images',
            'Require every backend shard to pass',
            'Download the backend shards on GitHub',
            'Download the backend shards on Forgejo',
            'Merge the backend shards',
            'Extract coverage metrics',
        ]);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
    }

    public function testARevisionPushThatBreaksOffIsRepeatedTwiceBeforeTheStepFails(): void
    {
        $push = $this->step($this->workflow('ci.yaml')['jobs']['build-and-push'], 'Push verified production image');
        $tools = $this->directory . '/tools-push';
        new Filesystem()->mkdir($tools);
        $refusal = 'if [ "$1" = push ] && [ "$(grep -c "^push" "$CALL_LOG")" -le "$REFUSALS" ]; then echo "broken pipe" >&2; exit 1; fi';
        file_put_contents($tools . '/docker', "#!/bin/sh\necho \"\$*\" >> \"\$CALL_LOG\"\n{$refusal}\n");
        file_put_contents($tools . '/sleep', "#!/bin/sh\necho \"sleep \$*\" >> \"\$CALL_LOG\"\n");
        chmod($tools . '/docker', 0755);
        chmod($tools . '/sleep', 0755);
        $run = function (string $server, int $refusals) use ($push, $tools): array {
            $calls = $this->directory . '/push-calls';
            new Filesystem()->remove($calls);
            $process = new Process(['/bin/bash', '-e', '-c', self::interpolate($push['run'], self::context($server) + ['steps' => []])], $this->directory, [
                'PATH' => $tools . ':' . getenv('PATH'),
                'CALL_LOG' => $calls,
                'REFUSALS' => (string) $refusals,
                'GITHUB_SERVER_URL' => $server,
                'REGISTRY' => 'registry.baander.app',
                'IMAGE_NAME' => 'baander',
                'PRODUCTION_IMAGE' => 'production',
                'PRODUCTION_WORKER_IMAGE' => 'worker',
                'PRODUCTION_OPERATOR_IMAGE' => 'operator',
                'PRODUCTION_IMAGE_ARM64' => 'production-arm64',
                'PRODUCTION_WORKER_IMAGE_ARM64' => 'worker-arm64',
                'PRODUCTION_OPERATOR_IMAGE_ARM64' => 'operator-arm64',
            ]);
            $process->run();
            $commands = file($calls, FILE_IGNORE_NEW_LINES) ?: [];

            return [
                'exit' => $process->getExitCode(),
                'pushes' => array_filter($commands, static fn(string $command): bool => str_starts_with($command, 'push ')) |> count(...),
                'pauses' => array_filter($commands, static fn(string $command): bool => str_starts_with($command, 'sleep ')) |> array_values(...),
                'reported' => str_contains($process->getOutput(), "broken pipe\n::error::Pushing registry.baander.app/baander:"),
            ];
        };

        foreach ([self::GITHUB => 6, self::FORGEJO => 3] as $server => $images) {
            self::assertSame(['exit' => 0, 'pushes' => $images, 'pauses' => [], 'reported' => false], $run($server, 0), $server);
            self::assertSame(['exit' => 0, 'pushes' => $images + 2, 'pauses' => ['sleep 15', 'sleep 60'], 'reported' => false], $run($server, 2), $server);
            self::assertSame(['exit' => 1, 'pushes' => 3, 'pauses' => ['sleep 15', 'sleep 60', 'sleep 0'], 'reported' => true], $run($server, 100), $server);
        }
    }

    public function testMasterOnlyWritesWaitForTheRunsCommitToBeTheHeadOfMaster(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $name = "Check that this run's commit is the head of master";
        $check = $this->step($jobs['build'], $name);
        self::assertSame($check, $this->step($jobs['build-and-push'], $name));
        self::assertSame($check, $this->step($jobs['frontend-quality'], $name));
        foreach ([self::GITHUB, self::FORGEJO] as $server) {
            self::assertTrue(self::runs($check, self::context($server)), $server);
            self::assertFalse(self::runs($check, self::context($server, 'pull_request')), $server);
        }

        $writes = [
            'build' => ['Save BuildKit cache (master only) on Forgejo', 'Save BuildKit cache (master only) on GitHub'],
            'build-and-push' => [
                'Move latest to the verified production image',
                'Download the coverage metrics on GitHub',
                'Download the coverage metrics on Forgejo',
                'Store baseline (master only) on Forgejo',
                'Store baseline (master only) on GitHub',
            ],
            'frontend-quality' => [
                'Store baseline (master only) on Forgejo',
                'Store baseline (master only) on GitHub',
                'Update yarn cache (master only) on Forgejo',
                'Update yarn cache (master only) on GitHub',
            ],
        ];
        foreach ($writes as $jobName => $guarded) {
            $order = array_column($jobs[$jobName]['steps'], 'name');
            foreach ($guarded as $write) {
                $step = $this->step($jobs[$jobName], $write);
                self::assertGreaterThan(array_search($name, $order, true), array_search($write, $order, true), $write);
                $server = str_ends_with($write, ' on Forgejo') ? self::FORGEJO : self::GITHUB;
                foreach (['true' => true, 'false' => false, '' => false] as $current => $expected) {
                    $context = self::context($server) + ['steps' => ['head' => ['outputs' => ['current' => (string) $current]]]];
                    self::assertSame($expected, self::runs($step, $context), $write . ' with current=' . $current);
                }
            }
        }
        $revision = $this->step($jobs['build-and-push'], 'Push verified production image');
        self::assertTrue(self::runs($revision, self::context(self::GITHUB) + ['steps' => ['head' => ['outputs' => ['current' => 'false']]]]), 'The revision tag names one commit, so an older run still pushes it');

        $tools = $this->directory . '/tools';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/git', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$CALL_LOG\"\n[ -z \"\$GIT_FAILS\" ] || exit 128\nprintf '%s\\trefs/heads/master\\n' \"\$MASTER_HEAD\"\n");
        chmod($tools . '/git', 0755);
        $sha = str_repeat('c', 40);
        foreach ([self::GITHUB => 'basic ', self::FORGEJO => 'token '] as $server => $scheme) {
            foreach ([$sha => 'current=true', str_repeat('d', 40) => 'current=false'] as $head => $output) {
                $file = $this->directory . '/output';
                new Filesystem()->remove([$file, $this->directory . '/calls']);
                new Process(['/bin/sh', '-e', '-c', self::interpolate($check['run'], self::context($server))], $this->directory, [
                    'PATH' => $tools . ':' . getenv('PATH'),
                    'CALL_LOG' => $this->directory . '/calls',
                    'MASTER_HEAD' => $head,
                    'GITHUB_OUTPUT' => $file,
                    'GITHUB_SERVER_URL' => $server,
                    'GIT_TOKEN' => 'local-test-token',
                ])->mustRun();
                self::assertSame($output . "\n", file_get_contents($file), $server);
                $call = (string) file_get_contents($this->directory . '/calls');
                self::assertStringContainsString('http.extraHeader=Authorization: ' . $scheme, $call);
                self::assertStringEndsWith("ls-remote origin refs/heads/master\n", $call);
            }
            // A forge that cannot be asked fails the step, so the guarded writes never run as if master stood still.
            foreach (['empty answer' => ['MASTER_HEAD' => ''], 'failed ls-remote' => ['MASTER_HEAD' => $sha, 'GIT_FAILS' => '1']] as $case => $variables) {
                $file = $this->directory . '/output-' . str_replace(' ', '-', $case);
                $process = new Process(['/bin/sh', '-e', '-c', self::interpolate($check['run'], self::context($server))], $this->directory, [
                    'PATH' => $tools . ':' . getenv('PATH'),
                    'CALL_LOG' => $this->directory . '/calls',
                    'GITHUB_OUTPUT' => $file,
                    'GITHUB_SERVER_URL' => $server,
                    'GIT_TOKEN' => 'local-test-token',
                    ...$variables,
                ]);
                self::assertNotSame(0, $process->run(), $server . ' ' . $case);
                self::assertFileDoesNotExist($file, $server . ' ' . $case);
            }
        }
    }

    public function testForgejoJobsRemoveOnlyTheWorkflowsRunImagesOlderThanADay(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $sweep = null;
        foreach (['build', ...self::IMAGE_CONSUMERS, 'cleanup'] as $jobName) {
            $step = $this->step($jobs[$jobName], 'Remove stale CI images on Forgejo');
            self::assertTrue(self::runs($step, self::context(self::FORGEJO)), $jobName);
            self::assertFalse(self::runs($step, self::context(self::GITHUB)), $jobName);
            $sweep ??= $step['run'];
            self::assertSame($sweep, $step['run'], $jobName);
        }

        $tools = $this->directory . '/tools-sweep';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/docker', <<<'SH'
            #!/bin/sh
            for last; do :; done
            case "$1 $2" in
                'image ls')
                    case "$last" in
                        baander-ci) printf '%s\n' baander-ci:90 baander-ci:90-worker baander-ci:101 ;;
                        baander-tooling) printf '%s\n' baander-tooling:90-1 ;;
                        *) echo "unexpected repository $last" >&2; exit 1 ;;
                    esac ;;
                'image inspect')
                    case "$last" in
                        *:101) echo "$RECENT" ;;
                        *) echo "$OLD" ;;
                    esac ;;
                'image rm') echo "$3" >> "$CALL_LOG" ;;
                *) echo "unexpected docker $*" >&2; exit 1 ;;
            esac
            SH);
        chmod($tools . '/docker', 0755);
        $log = $this->directory . '/sweep-removals';
        new Process(['/bin/sh', '-e', '-c', $sweep], $this->directory, [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $log,
            'OLD' => gmdate('Y-m-d\TH:i:s', time() - 2 * 86400) . '.123456789Z',
            'RECENT' => gmdate('Y-m-d\TH:i:s', time() - 3600) . '.123456789Z',
        ])->mustRun();
        self::assertSame(['baander-ci:90', 'baander-ci:90-worker', 'baander-tooling:90-1'], file($log, FILE_IGNORE_NEW_LINES));
    }

    public function testTheCleanupJobRemovesTheRunsImagesOnForgejoAfterEveryConsumer(): void
    {
        $jobs = $this->workflow('ci.yaml')['jobs'];
        $cleanup = $jobs['cleanup'];
        $consumers = array_keys(array_filter($jobs, static fn(array $job): bool => in_array('build', (array) ($job['needs'] ?? []), true) && $job !== $cleanup));
        self::assertSame(['build', ...$consumers, 'production-image', 'build-and-push'], $cleanup['needs']);
        self::assertTrue(self::condition($cleanup['if'], self::context(self::FORGEJO)));
        self::assertFalse(self::condition($cleanup['if'], self::context(self::GITHUB)));
        self::assertStringStartsWith('always() && ', $cleanup['if']);
        self::assertIsInt($cleanup['timeout-minutes']);
        $remove = self::interpolate($this->step($cleanup, "Remove this run's images")['run'], self::context(self::FORGEJO));

        $tools = $this->directory . '/tools-cleanup';
        new Filesystem()->mkdir($tools);
        file_put_contents($tools . '/docker', <<<'SH'
            #!/bin/sh
            for last; do :; done
            case "$1 $2" in
                'image ls')
                    case "$last" in
                        baander-ci) printf '%s\n' baander-ci:101-1 baander-ci:101-1-worker baander-ci:101-1-proxy baander-ci:101-2-production baander-ci:1010-1 baander-ci:90-1 ;;
                        baander-tooling) printf '%s\n' baander-tooling:101-2 baander-tooling:90-1 ;;
                        *) echo "unexpected repository $last" >&2; exit 1 ;;
                    esac ;;
                'image rm') echo "$3" >> "$CALL_LOG" ;;
                *) echo "unexpected docker $*" >&2; exit 1 ;;
            esac
            SH);
        chmod($tools . '/docker', 0755);
        $log = $this->directory . '/cleanup-removals';
        new Process(['/bin/sh', '-e', '-c', $remove], $this->directory, ['PATH' => $tools . ':' . getenv('PATH'), 'CALL_LOG' => $log])->mustRun();
        self::assertSame(
            ['baander-ci:101-1', 'baander-ci:101-1-worker', 'baander-ci:101-1-proxy', 'baander-ci:101-2-production', 'baander-tooling:101-2'],
            file($log, FILE_IGNORE_NEW_LINES),
            'Every attempt of this run, and no other run',
        );
        foreach (self::IMAGE_CONSUMERS as $jobName) {
            foreach ($jobs[$jobName]['steps'] as $step) {
                self::assertDoesNotMatchRegularExpression('~docker image rm[^\n]*CI_IMAGE~', $step['run'] ?? '', $jobName . ' ' . $step['name']);
            }
        }
    }

    /**
     * Every program that a run script in the tree hands node (nodeSources()) and that the shell or
     * Actions expands before node reads it: an Actions expression in any quoting, or a shell expansion
     * in a double-quoted or bare segment or an unquoted heredoc.
     *
     * @param array<string, array{source: string, document: array<string, mixed>}> $documents
     * @return list<string>
     */
    private static function nodeSourceViolations(array $documents): array
    {
        $violations = [];
        foreach ($documents as $path => ['document' => $document]) {
            $jobs = isset($document['runs']['steps']) ? ['(composite action)' => $document['runs']] : $document['jobs'] ?? [];
            foreach ($jobs as $jobName => $job) {
                foreach ($job['steps'] ?? [] as $index => $step) {
                    foreach (self::nodeSources((string) ($step['run'] ?? '')) as $segments) {
                        $expansion = self::nodeSourceExpansion($segments);
                        if ($expansion !== null) {
                            $violations[] = sprintf('%s, job %s, step "%s": node source holds %s', $path, $jobName, $step['name'] ?? $step['id'] ?? '#' . $index, $expansion);
                        }
                    }
                }
            }
        }
        return $violations;
    }

    /**
     * The program each node call in a shell script is handed, as the segments the shell reads it in:
     * the word after -e, --eval, -p, --print or -pe (separated by whitespace or, for the long flags,
     * an equals sign), split into its adjacent quoted and bare segments, and the body of a heredoc
     * that node reads as its program. A bare segment and an unquoted heredoc's body expand as
     * double-quoted text does. Line continuations are joined first.
     *
     * @return list<list<array{quote: string, source: string}>>
     */
    private static function nodeSources(string $script): array
    {
        $script = str_replace("\\\n", ' ', $script);
        preg_match_all('~\bnode(?:\s+-\S+)*?\s+(?:-p?e|--eval|-p|--print)(?:=|\s+(?!-))~', $script, $calls, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $sources = array_map(static fn (array $call): array => self::shellWordSegments($script, $call[0][1] + strlen($call[0][0])), $calls);
        preg_match_all('~\bnode(?:\s+-\S+)*?(?:\s+-)?\s*<<-?\s*([\'"]?)(\w+)\1[^\n]*\n(.*?)^\s*\2\s*$~ms', $script, $heredocs, PREG_SET_ORDER);
        foreach ($heredocs as [, $delimiterQuote, , $body]) {
            $sources[] = [['quote' => $delimiterQuote === '' ? '"' : "'", 'source' => $body]];
        }
        return $sources;
    }

    /**
     * The segments of the shell word at $offset: single-quoted, double-quoted (a backslash escapes
     * the next character) and bare runs up to whitespace or a control operator. A bare run counts as
     * double-quoted, since the shell expands both.
     *
     * @return list<array{quote: string, source: string}>
     */
    private static function shellWordSegments(string $script, int $offset): array
    {
        $segments = [];
        while (preg_match('~\G(?:\'([^\']*)\'?|"((?:[^"\\\\]|\\\\.)*)"?|((?:[^\s\'";|&<>)\\\\]|\\\\.)+))~s', $script, $match, 0, $offset) === 1) {
            $segments[] = $match[0][0] === "'"
                ? ['quote' => "'", 'source' => $match[1]]
                : ['quote' => '"', 'source' => $match[0][0] === '"' ? $match[2] : $match[3]];
            $offset += strlen($match[0]);
        }
        return $segments;
    }

    /** @param list<array{quote: string, source: string}> $segments */
    private static function nodeSourceExpansion(array $segments): ?string
    {
        foreach ($segments as ['quote' => $quote, 'source' => $source]) {
            if (str_contains($source, '${{')) {
                return 'an Actions expression';
            }
            if ($quote === '"' && preg_match('~(?<!\\\\)(?:\$(?:\w+|\{[^}]*\}?|\(|[@*#?!$-])|`)~', $source, $match) === 1) {
                return 'the shell expansion ' . $match[0];
            }
        }
        return null;
    }

    /** @return array<string, array{source: string, document: array<string, mixed>}> */
    private static function documents(string $root): array
    {
        $documents = [];
        $files = [
            ...glob($root . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE),
            ...glob($root . '/.github/actions/*/action.{yml,yaml}', GLOB_BRACE),
        ];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $documents[substr($file, strlen($root) + 1)] = ['source' => $source, 'document' => Yaml::parse($source)];
        }
        return $documents;
    }

    /** @return array<string, mixed> */
    private static function syntheticWorkflow(): array
    {
        return [
            'name' => 'Synthetic',
            'on' => ['pull_request' => ['types' => ['opened']], 'push' => ['branches' => ['master']]],
            'permissions' => ['contents' => 'read'],
            'concurrency' => ['group' => 'synthetic-${{ github.ref }}', 'cancel-in-progress' => self::CANCEL_PULL_REQUESTS],
            'jobs' => ['gate' => [
                'runs-on' => self::RUNS_ON,
                'steps' => [['name' => 'Gate', 'run' => 'true']],
            ]],
        ];
    }

    /**
     * Every rule the shared tree must keep on both forges.
     *
     * @param array<string, array{source: string, document: array<string, mixed>}> $documents
     * @return list<string>
     */
    private static function treeViolations(array $documents): array
    {
        $violations = [];
        foreach ($documents as $path => ['source' => $source, 'document' => $document]) {
            if (preg_match('~(?<![\w./-])forgejo\.[a-z_]|forgejo_server_version~', $source)) {
                $violations[] = $path . ': uses a Forgejo-only context; use github.* on both forges';
            }
            $isWorkflow = str_starts_with($path, '.github/workflows/');
            $forgejoComposite = str_starts_with($path, '.github/actions/forgejo-');
            $steps = $isWorkflow
                ? array_merge(...(array_map(static fn(array $job): array => $job['steps'] ?? [], $document['jobs'] ?? []) |> array_values(...)))
                : $document['runs']['steps'] ?? [];
            foreach ($steps as $step) {
                $uses = $step['uses'] ?? null;
                if ($uses === null || str_starts_with($uses, './')) {
                    continue;
                }
                $label = $path . ': ' . $uses;
                if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $uses)) {
                    if (!$forgejoComposite || !str_starts_with($uses, 'https://code.forgejo.org/forgejo/')) {
                        $violations[] = $label . ' is a full-URL action reference';
                    }
                }
                if (!preg_match('~@[0-9a-f]{40}$~', $uses)) {
                    $violations[] = $label . ' is not pinned to a commit SHA';
                }
            }
            if ($isWorkflow) {
                array_push($violations, ...self::workflowViolations($path, $document));
            } else {
                // A workflow for pull requests may call a shared action, so its steps keep the same rules.
                foreach ($steps as $step) {
                    array_push($violations, ...self::stepViolations($path . ' ' . ($step['name'] ?? $step['uses'] ?? 'step'), $step, true));
                }
            }
        }
        return $violations;
    }

    /**
     * @param array<string, mixed> $workflow
     * @return list<string>
     */
    private static function workflowViolations(string $path, array $workflow): array
    {
        $violations = [];
        // A newer push may cancel a gate workflow run on the same ref, and a full run has a
        // group of its own; every other workflow keeps its master runs.
        $cancelInProgress = $workflow['concurrency']['cancel-in-progress'] ?? null;
        if ($path === '.github/workflows/ci.yaml') {
            if (!isset($workflow['concurrency']['group']) || $cancelInProgress !== true) {
                $violations[] = $path . ': needs concurrency per ref that cancels the run in progress';
            }
        } elseif (!isset($workflow['concurrency']['group']) || $cancelInProgress !== self::CANCEL_PULL_REQUESTS) {
            $violations[] = $path . ': needs concurrency per ref that cancels in progress only for pull requests';
        }
        $permissions = $workflow['permissions'] ?? null;
        if (!is_array($permissions) || in_array('write', $permissions, true)) {
            $violations[] = $path . ': needs top-level permissions without write access';
        }
        $triggers = is_array($workflow['on'] ?? null) ? (array_is_list($workflow['on']) ? $workflow['on'] : array_keys($workflow['on'])) : [$workflow['on'] ?? ''];
        $pullRequests = in_array('pull_request', $triggers, true);
        foreach ($workflow['jobs'] ?? [] as $name => $job) {
            $where = $path . ' ' . $name;
            $steps = $job['steps'] ?? [];
            $writesPackages = array_any($steps, self::writesPackages(...));
            $browsers = array_any($steps, static fn(array $step): bool => str_contains($step['run'] ?? '', 'playwright install'));
            if ($browsers && isset($job['container']) && ($job['env']['HOME'] ?? null) !== '/root') {
                $violations[] = $where . ': a container job that installs Playwright browsers sets HOME to /root, because Firefox refuses the runner-owned home directory GitHub mounts';
            }
            $comments = array_any($steps, static fn(array $step): bool => self::writeKind($step) === 'comment');
            if ($writesPackages !== (($job['permissions']['packages'] ?? null) === 'write')) {
                $violations[] = $where . ': only jobs that publish or write to the package store request packages: write, and every such job does';
            }
            if ($comments !== (($job['permissions']['pull-requests'] ?? null) === 'write')) {
                $violations[] = $where . ': only commenting jobs request pull-requests: write, and every commenting job does';
            }
            $matrix = $job['strategy']['matrix'] ?? [];
            $entries = $matrix['include'] ?? [array_map(static fn(mixed $value): mixed => is_array($value) ? $value[0] : $value, $matrix)];
            foreach ($entries as $entry) {
                $label = static fn(string $server, string $event = 'push', ?string $head = null): mixed => self::interpolate($job['runs-on'] ?? '', self::context($server, $event, $head, $entry));
                $github = $label(self::GITHUB);
                if (!is_string($github) || !preg_match('~^(?:ubuntu|windows|macos)-[\w.-]+$~', $github) || $label(self::GITHUB, 'pull_request', self::FORK) !== $github
                    || $label(self::FORGEJO) !== 'docker-cli' || $label(self::FORGEJO, 'pull_request') !== 'docker-cli' || $label(self::FORGEJO, 'pull_request', self::FORK) !== self::FORK_LABEL) {
                    $violations[] = $where . ': runs-on must resolve to a hosted label on GitHub and to docker-cli on Forgejo, except a Forgejo pull request from a fork, which resolves to ' . self::FORK_LABEL . ' so no fork job reaches the runner that holds the Docker socket';
                }
            }
            $container = $job['container'] ?? null;
            $image = is_array($container) ? ($container['image'] ?? null) : $container;
            foreach ($image === null ? [] : [self::GITHUB, self::FORGEJO] as $server) {
                $resolved = self::interpolate($image, self::context($server, matrix: $entries[0] ?? []));
                if (!is_string($resolved) || preg_match('~(?:@sha256:[0-9a-f]{64}|:[0-9a-f]{40})$~D', $resolved) !== 1) {
                    $violations[] = $where . ': the job container must be pinned by digest or by a commit tag on ' . $server . ', because a mutable tag can change what the job runs';
                }
            }
            foreach ([$job, ...$steps] as $subject) {
                foreach ([self::GITHUB, self::FORGEJO] as $server) {
                    $timeout = self::timeout($subject, self::context($server));
                    if ($timeout !== null && $timeout <= 0) {
                        $violations[] = $where . ': timeout-minutes must resolve to minutes on ' . $server;
                    }
                }
            }
            foreach ($steps as $step) {
                $label = $where . ' ' . ($step['name'] ?? $step['uses'] ?? 'step');
                $run = $step['run'] ?? '';
                $init = preg_match('~^\s*git init -q\s*$~m', $run, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
                $safe = strpos($run, 'git config --global --add safe.directory "$PWD"');
                if ($init !== null && ($safe === false || $safe > $init)) {
                    $violations[] = $label . ': must trust the workspace as a safe directory before initialising it, because the job container user does not own it on GitHub';
                }
                if (str_contains($run, 'emsdk_env.sh') && ($step['shell'] ?? null) !== 'bash') {
                    $violations[] = $label . ': must run under bash, because emsdk_env.sh cannot find its directory under the sh that GitHub uses by default in a job container';
                }
                array_push($violations, ...self::stepViolations($label, $step, $pullRequests, $job));
            }
        }
        return $violations;
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $job
     * @return list<string>
     */
    private static function stepViolations(string $label, array $step, bool $pullRequests, array $job = []): array
    {
        $violations = [];
        if ($pullRequests && self::writes($step)) {
            $fork = array_any(
                [self::GITHUB, self::FORGEJO],
                static fn(string $server): bool => self::runs($step, self::context($server, 'pull_request', self::FORK), $job),
            );
            if (!str_contains((string) ($step['if'] ?? ''), self::TRUSTED) || $fork) {
                $violations[] = $label . ': write step lacks the trusted-run guard';
            }
        }
        if (preg_match('~(?:^|\s)(?:-v|--volume)[=\s]+["\']?/|--mount[=\s][^\n]*\b(?:src|source)=/~m', $step['run'] ?? '')
            && (!str_contains((string) ($step['if'] ?? ''), self::FORGE) || self::runs($step, self::context(self::FORGEJO), $job))) {
            $violations[] = $label . ': mounts host paths without the GitHub-only forge guard';
        }
        return $violations;
    }

    /** @param array<string, mixed> $step */
    private static function writes(array $step): bool
    {
        return self::writeKind($step) !== null;
    }

    /**
     * Publishing an image or saving to the Forgejo package store; Forgejo may scope its workflow
     * token by the job's permissions, so both need packages: write.
     *
     * @param array<string, mixed> $step
     */
    private static function writesPackages(array $step): bool
    {
        return in_array(self::writeKind($step), ['publish', 'mirror'], true) || preg_match('~ci-package-store\.php (?:save|store)\b~', $step['run'] ?? '') === 1;
    }

    /** @param array<string, mixed> $step */
    private static function writeKind(array $step): ?string
    {
        $run = $step['run'] ?? '';
        return match (true) {
            str_starts_with($step['uses'] ?? '', 'actions/cache/save@'),
            preg_match('~ci-package-store\.php (?:save|store)\b~', $run) === 1 => 'cache save',
            preg_match('~ci-image-mirror\.php copy\b~', $run) === 1 => 'mirror',
            str_contains($run, 'docker login') => 'login',
            preg_match('~docker push|--push\b|docker buildx imagetools create\b~', $run) === 1 => 'publish',
            preg_match('~/issues/[^/\s]+/comments~', $run) === 1 => 'comment',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $workflow
     * @return list<string> operation, package, file and path of the package store call
     */
    private static function packageStoreCall(array $step, array $workflow, string $job): array
    {
        self::assertMatchesRegularExpression('~^php scripts/ci-package-store\.php (\w+) "\$(\w+)" (\S+) "?([^"\s]+)"?$~', trim($step['run']));
        preg_match('~^php scripts/ci-package-store\.php (\w+) "\$(\w+)" (\S+) "?([^"\s]+)"?$~', trim($step['run']), $call);
        self::assertSame('${{ secrets.GITHUB_TOKEN }}', $step['env']['FORGEJO_TOKEN'] ?? null);
        return [$call[1], $workflow['jobs'][$job]['env'][$call[2]] ?? $workflow['env'][$call[2]], $call[3], $call[4]];
    }

    /** @return array{steps: array<string, array{outputs: array{'cache-hit': string}}>} */
    private static function cacheHit(string $id, string $hit): array
    {
        return ['steps' => [$id => ['outputs' => ['cache-hit' => $hit]]]];
    }

    /** @return list<string> the patterns of files that a cache key hashes */
    private static function hashedFiles(string $key): array
    {
        self::assertSame(1, preg_match('~\bhashFiles\((.+?)\)~', $key, $arguments), $key);
        preg_match_all("~'([^']+)'~", $arguments[1], $patterns);
        return $patterns[1];
    }

    /**
     * What a build of one target copies from the repository before its source as a whole.
     *
     * @return list<string>
     */
    private static function dockerfileSources(string $dockerfile, string $target): array
    {
        $stage = '';
        $needs = $sources = [];
        foreach (explode("\n", str_replace("\\\n", ' ', $dockerfile)) as $line) {
            if (preg_match('~^FROM (\S+)(?: AS (\S+))?$~', $line, $from) === 1) {
                $stage = $from[2] ?? '';
                $needs[$stage] = [$from[1]];
            } elseif (preg_match('~^COPY .*--from=(\S+)~', $line, $from) === 1) {
                $needs[$stage][] = $from[1];
            } elseif (str_starts_with($line, 'COPY ')) {
                $paths = array_values(array_filter(preg_split('~\s+~', substr($line, 5)) ?: [], static fn(string $word): bool => $word !== '' && !str_starts_with($word, '--')));
                array_push($sources[$stage], ...array_slice($paths, 0, -1));
            }
            $sources[$stage] ??= [];
        }
        $reached = [];
        for ($queue = [$target]; $queue !== [];) {
            $next = array_shift($queue);
            if (!isset($reached[$next]) && isset($needs[$next])) {
                $reached[$next] = $sources[$next];
                array_push($queue, ...$needs[$next]);
            }
        }
        self::assertContains('.', $reached[$target]);
        $copied = array_merge(...array_values($reached));
        $paths = array_map(static fn(string $path): string => preg_replace('~^\./|/$~', '', $path), $copied);
        return array_diff($paths, ['.', '.env.example']) |> array_unique(...) |> array_values(...);
    }

    /**
     * The caches that each workflow saves: the key by its name, which is its part before the first expression.
     *
     * @param array<string, array{source: string, document: array<string, mixed>}> $documents
     * @return array<string, array<string, string>>
     */
    private static function savedCaches(array $documents): array
    {
        $names = static function (array $job) use (&$names, $documents): array {
            $matrix = $job['strategy']['matrix']['include'] ?? [[]];
            $saved = [];
            foreach ($job['steps'] ?? [] as $step) {
                $uses = explode('@', $step['uses'] ?? '')[0];
                if ($uses === 'actions/cache/save' || $uses === 'actions/cache') {
                    $key = $step['with']['key'];
                    if (preg_match('~^\$\{\{ steps\.([\w-]+)\.outputs\.cache-primary-key \}\}$~', $key, $id) === 1) {
                        $key = array_find($job['steps'], static fn(array $other): bool => ($other['id'] ?? null) === $id[1])['with']['key'];
                    }
                    foreach ($matrix as $entry) {
                        $named = preg_replace_callback('~\$\{\{ matrix\.([\w-]+) \}\}~', static fn(array $value): string => $entry[$value[1]], $key);
                        $saved[explode('${{', $named)[0]] = $named;
                    }
                    continue;
                }
                $saved += match ($uses) {
                    '', 'actions/cache/restore', 'actions/checkout', 'actions/upload-artifact', 'actions/download-artifact',
                    self::FORGEJO_UPLOAD_ARTIFACT, './.github/actions/forgejo-download-artifact' => [],
                    'actions/setup-python' => isset($step['with']['cache']) ? self::fail('setup-python saves a cache under a name of its own.') : [],
                    // These two save what they downloaded, under names of their own.
                    'msys2/setup-msys2' => ($step['with']['cache'] ?? true) ? ['msys2-pkgs-' => 'msys2-pkgs-'] : [],
                    'jurplel/install-qt-action' => ($step['with']['cache'] ?? false) ? ['install-qt-action-' => 'install-qt-action-'] : [],
                    self::MEDIA_PREFIX_ACTION => ($step['with']['save'] ?? 'true') === 'true' ? $names($documents[substr($uses, 2) . '/action.yml']['document']['runs']) : [],
                    default => self::fail('Say here whether ' . $uses . ' saves a cache, and under which name.'),
                };
            }
            return $saved;
        };
        $saves = [];
        foreach ($documents as $path => ['document' => $document]) {
            $saved = [];
            foreach ($document['jobs'] ?? [] as $job) {
                $saved += $names($job);
            }
            if ($saved !== []) {
                $saves[$path] = $saved;
            }
        }
        return $saves;
    }

    /** @param array<string, mixed> $subject
     *  @param array<string, mixed> $context
     */
    private static function timeout(array $subject, array $context): ?int
    {
        if (!isset($subject['timeout-minutes'])) {
            return null;
        }
        $value = self::interpolate($subject['timeout-minutes'], $context);
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }

    /**
     * Whether a step runs, given its job's condition. A missing condition means success().
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $context
     * @param array<string, mixed> $job
     */
    private static function runs(array $step, array $context, array $job = []): bool
    {
        return self::condition($job['if'] ?? null, $context) && self::condition($step['if'] ?? null, $context);
    }

    /** @param array<string, mixed> $context */
    private static function condition(mixed $condition, array $context): bool
    {
        if ($condition === null || is_bool($condition)) {
            return $condition ?? true;
        }
        $expression = preg_match('~^\s*\$\{\{(.*)\}\}\s*$~s', (string) $condition, $match) ? $match[1] : (string) $condition;
        return self::truthy(self::evaluate($expression, $context));
    }

    /**
     * Replaces every `${{ }}` expression; a value that is one expression keeps its type.
     *
     * @param array<string, mixed> $context
     */
    private static function interpolate(mixed $value, array $context): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('~^\$\{\{((?:(?!\}\}).)*)\}\}$~s', $value, $match)) {
            return self::evaluate($match[1], $context);
        }
        return preg_replace_callback(
            '~\$\{\{((?:(?!\}\}).)*)\}\}~s',
            static fn(array $match): string => self::text(self::evaluate($match[1], $context)),
            $value,
        );
    }

    /**
     * Evaluates the expression subset the workflows use: literals, context properties, `!`,
     * `==`, `!=`, `&&`, `||`, parentheses and the status and string functions.
     *
     * @param array<string, mixed> $context
     */
    private static function evaluate(string $expression, array $context): mixed
    {
        $tokens = [];
        $source = trim($expression);
        for ($offset = 0; $offset < strlen($source); $offset += strlen($match[0])) {
            if (!preg_match('~\G\s*(\|\||&&|==|!=|[!()\[\],.]|\'(?:[^\']|\'\')*\'|\d+(?:\.\d+)?|[A-Za-z_][\w-]*|\*)\s*~', $source, $match, 0, $offset)) {
                self::fail('Cannot tokenize expression: ' . $expression);
            }
            $tokens[] = $match[1];
        }
        $position = 0;
        $value = self::parseOr($tokens, $position, $context);
        self::assertSame(count($tokens), $position, 'Unparsed expression: ' . $expression);
        return $value;
    }

    /** @param list<string> $tokens
     *  @param array<string, mixed> $context
     */
    private static function parseOr(array $tokens, int &$position, array $context): mixed
    {
        $value = self::parseAnd($tokens, $position, $context);
        while (($tokens[$position] ?? null) === '||') {
            ++$position;
            $right = self::parseAnd($tokens, $position, $context);
            $value = self::truthy($value) ? $value : $right;
        }
        return $value;
    }

    /** @param list<string> $tokens
     *  @param array<string, mixed> $context
     */
    private static function parseAnd(array $tokens, int &$position, array $context): mixed
    {
        $value = self::parseEquality($tokens, $position, $context);
        while (($tokens[$position] ?? null) === '&&') {
            ++$position;
            $right = self::parseEquality($tokens, $position, $context);
            $value = self::truthy($value) ? $right : $value;
        }
        return $value;
    }

    /** @param list<string> $tokens
     *  @param array<string, mixed> $context
     */
    private static function parseEquality(array $tokens, int &$position, array $context): mixed
    {
        $value = self::parseUnary($tokens, $position, $context);
        while (in_array($tokens[$position] ?? null, ['==', '!='], true)) {
            $operator = $tokens[$position++];
            $equal = self::equals($value, self::parseUnary($tokens, $position, $context));
            $value = $operator === '==' ? $equal : !$equal;
        }
        return $value;
    }

    /** @param list<string> $tokens
     *  @param array<string, mixed> $context
     */
    private static function parseUnary(array $tokens, int &$position, array $context): mixed
    {
        if (($tokens[$position] ?? null) === '!') {
            ++$position;
            return !self::truthy(self::parseUnary($tokens, $position, $context));
        }
        return self::parsePrimary($tokens, $position, $context);
    }

    /** @param list<string> $tokens
     *  @param array<string, mixed> $context
     */
    private static function parsePrimary(array $tokens, int &$position, array $context): mixed
    {
        $token = $tokens[$position++] ?? self::fail('Unexpected end of expression');
        if ($token === '(') {
            $value = self::parseOr($tokens, $position, $context);
            self::assertSame(')', $tokens[$position++] ?? null);
            return $value;
        }
        if ($token[0] === "'") {
            return str_replace("''", "'", substr($token, 1, -1));
        }
        if (is_numeric($token)) {
            return $token + 0;
        }
        $literal = match (strtolower($token)) {
            'true' => [true],
            'false' => [false],
            'null' => [null],
            default => [],
        };
        if ($literal !== []) {
            return $literal[0];
        }
        if (($tokens[$position] ?? null) === '(') {
            ++$position;
            $arguments = [];
            while (($tokens[$position] ?? null) !== ')') {
                $arguments[] = self::parseOr($tokens, $position, $context);
                if (($tokens[$position] ?? null) === ',') {
                    ++$position;
                }
            }
            ++$position;
            $text = array_map(self::text(...), $arguments);
            return match (strtolower($token)) {
                'always', 'success' => true,
                'failure', 'cancelled' => false,
                'startswith' => str_starts_with(strtolower($text[0]), strtolower($text[1])),
                'endswith' => str_ends_with(strtolower($text[0]), strtolower($text[1])),
                'contains' => str_contains(strtolower($text[0]), strtolower($text[1])),
                'format' => preg_replace_callback('/\{(\d+)\}/', static fn(array $match): string => $text[(int) $match[1] + 1] ?? '', $text[0]),
                default => self::fail('Unsupported expression function: ' . $token),
            };
        }
        $value = $context[$token] ?? null;
        while (in_array($tokens[$position] ?? null, ['.', '['], true)) {
            if ($tokens[$position++] === '.') {
                $key = $tokens[$position++];
            } else {
                $key = self::text(self::parseOr($tokens, $position, $context));
                self::assertSame(']', $tokens[$position++] ?? null);
            }
            $value = is_array($value) ? $value[$key] ?? null : null;
        }
        return $value;
    }

    private static function equals(mixed $left, mixed $right): bool
    {
        if (is_string($left) && is_string($right)) {
            return strcasecmp($left, $right) === 0;
        }
        if (gettype($left) === gettype($right)) {
            return $left === $right;
        }
        $number = static fn(mixed $value): float => match (true) {
            $value === null => 0.0,
            is_bool($value) => (float) $value,
            is_numeric($value) => (float) $value,
            default => NAN,
        };
        return $number($left) === $number($right);
    }

    private static function truthy(mixed $value): bool
    {
        return !in_array($value, [null, false, 0, 0.0, ''], true);
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }

    private function registryRecipe(string $mode, bool $configured, int $validationExit = 0, int $storageHelperExit = 0): Process
    {
        $tools = $this->directory . '/tools';
        $root = dirname(__DIR__, 5);
        new Filesystem()->mkdir([$tools, $this->directory . '/scripts', $this->directory . '/relay/tests', $this->directory . '/relay/vendor']);
        foreach (['test.php', 'bootstrap.php'] as $name) {
            copy($root . '/scripts/' . $name, $this->directory . '/scripts/' . $name);
        }
        symlink($root . '/scripts/vendor', $this->directory . '/scripts/vendor');
        // Keep the real launcher and orchestrator; isolate the dedicated mount and harness processes.
        $storage = <<<'PHP'
<?php
namespace Baander\Registry\Qualification;
final class BoundedStorage
{
    public static function validateRoot(string $root): array
    {
        file_put_contents(getenv('CALL_LOG'), 'validateRoot ' . $root . "\n", FILE_APPEND);
        $status = (int) getenv('VALIDATION_EXIT');
        if ($status !== 0) {
            throw new \RuntimeException('Unsafe storage fixture.', $status);
        }
        return [];
    }
}
PHP;
        file_put_contents(
            $this->directory . '/relay/tests/BoundedStorage.php',
            $storage,
        );
        file_put_contents(
            $this->directory . '/relay/vendor/autoload.php',
            "<?php\n\$loader = require " . var_export($root . '/relay/vendor/autoload.php', true) . ";\n"
            . '$loader->addClassMap('
            . var_export(['Baander\\Registry\\Qualification\\BoundedStorage' => $this->directory . '/relay/tests/BoundedStorage.php'], true)
            . ");\nreturn \$loader;\n",
        );
        $contract = <<<'PHP'
<?php
$name = basename(__FILE__);
file_put_contents(getenv('CALL_LOG'), $name . ' ' . implode(' ', array_slice($argv, 1)) . "\n", FILE_APPEND);
exit(match ($name) {
    'test_storage_cleanup.php' => (int) getenv('STORAGE_HELPER_EXIT'),
    'run_storage_contract.php' => 47,
    default => 0,
});
PHP;
        foreach ([
            'test_cluster_cleanup',
            'test_storage_cleanup',
            'test_runtime_lifecycle',
            'test_cluster_convergence',
            'run_rqlite_contract',
            'run_transport_contract',
            'run_http_contract',
            'run_cluster_contract',
            'run_restore_contract',
            'run_storage_contract',
            'run_load_smoke',
        ] as $name) {
            file_put_contents($this->directory . '/relay/tests/' . $name . '.php', $contract);
        }
        $stub = <<<'SH'
#!/bin/bash
tool="${0##*/}"
printf '%s %s\n' "$tool" "$*" >> "$CALL_LOG"
case "$tool" in
    tar)
        if [[ "$*" == *openssl.tar.gz* ]]; then
            mkdir -p "$4/openssl-3.5.9"
            printf '#!/bin/sh\nexit 0\n' > "$4/openssl-3.5.9/Configure"
            chmod +x "$4/openssl-3.5.9/Configure"
        fi
        ;;
esac
exit 0
SH;
        foreach (['cmake', 'ninja', 'c++', 'clang', 'clang++', 'make', 'perl', 'curl', 'openssl', 'python3', 'sha256sum', 'pkg-config', 'tar', 'ctest'] as $tool) {
            file_put_contents($tools . '/' . $tool, $stub);
            chmod($tools . '/' . $tool, 0755);
        }

        $process = new Process([PHP_BINARY, 'scripts/test.php', 'run', 'registry', $mode], $this->directory, [
            'PATH' => $tools . ':' . getenv('PATH'),
            'CALL_LOG' => $this->directory . '/registry-calls',
            'VALIDATION_EXIT' => (string) $validationExit,
            'STORAGE_HELPER_EXIT' => (string) $storageHelperExit,
            'REGISTRY_FULL_DISK_ROOT' => $configured ? '/run/baander-registry-full-disk' : false,
        ]);
        $process->setTimeout(10);
        return $process;
    }

    private function registryCalls(): string
    {
        $log = $this->directory . '/registry-calls';
        return file_exists($log) ? file_get_contents($log) : '';
    }

    /** @param list<string> $arguments */
    private function git(array $arguments, ?string $directory = null): string
    {
        $process = new Process(['git', ...$arguments], $directory);
        $process->mustRun();
        return $process->getOutput();
    }
}
