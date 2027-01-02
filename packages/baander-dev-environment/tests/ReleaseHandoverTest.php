<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\HandoverFailed;
use Baander\DevEnvironment\Release\ReleaseBuilder;
use Baander\DevEnvironment\Release\ReleaseHandover;
use Baander\DevEnvironment\Release\Updater;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\State\ReleaseContract;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Build\SourceUnavailable;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

/**
 * The controller that decides, and the code of a release that it has started for that release. The
 * release's code is a script here, in a source tree with the contract of the real one.
 */
final class ReleaseHandoverTest extends TestCase
{
    /** What each script knows: its step, the saved record, a way to save it, and a log of the steps. */
    private const string PRELUDE = <<<'PHP'
        <?php
        $root = $argv[2];
        $record = $root . '/persistent/state.json';
        $state = json_decode(file_get_contents($record), true);
        $save = static function (array $values) use (&$state, $record): void {
            file_put_contents($record, json_encode($state = array_replace($state, $values)));
        };
        $ready = static fn(): array => ['phase' => 'ready', 'running_revision' => $state['handover']['revision'], 'readiness' => ['web_ready' => true], 'failure' => null];
        $fail = static function (string $reason) use ($save, &$state): never {
            $save(['handover' => [...$state['handover'], 'error' => $reason]]);
            exit(1);
        };
        $save(['handover' => [...$state['handover'], 'accepted' => ['process' => getmypid(), 'at' => date(DATE_ATOM)]]]);
        file_put_contents($root . '/steps', $state['handover']['revision'] . ':' . $state['handover']['step'] . "\n", FILE_APPEND);

        PHP;

    private string $root;
    private InstanceStateStore $store;
    private EngineExecutor $executor;
    private Updater $updater;
    private ReleaseHandover $handover;
    private ReleaseBuilder&MockObject $builder;
    /** @var array<string,mixed> */
    private array $instance;
    /** @var list<string> */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-handover-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->root);
        $this->store = new InstanceStateStore($this->root . '/state');
        $this->executor = new EngineExecutor(ExecutionContext::bounded(60, ProcessEnvironment::clean()));
        $this->instance = [
            'id' => 'persistent', 'kind' => 'persistent', 'repository' => '/disposable/remote', 'project' => 'handover-test',
            'hostname' => 'baander.test', 'compose_file' => '/disposable/compose.json', 'docker' => DevelopmentCommandExecutor::target('/bin/true'),
            'phase' => 'ready', 'running_revision' => 'old', 'readiness' => ['web_ready' => true], 'initialization' => 'complete',
        ];
        $this->instance['release'] = DevelopmentCommandExecutor::release(['revision' => 'old', 'source' => $this->source('old', '$save($ready());')], $this->instance);
        $this->store->save('persistent', $this->instance);
        $this->store->setEnabled('persistent', true);
        $this->updater = new class ($this->store, $this->executor, notice: function (string $line): void {
            $this->notices[] = $line;
        }, handover: $this->handover = new ReleaseHandover($this->store, $this->executor)) extends Updater {
            public function head(array $instance): string
            {
                return $instance['repository'] === 'away' ? throw new WorkflowError('Remote master could not be resolved.') : 'new';
            }
        };
        $this->updater->builder = $this->builder = $this->createMock(ReleaseBuilder::class);
        $this->builder->expects(self::never())->method('prepare');
        // Every step of a start goes through these two, so the deciding controller must not reach them.
        $this->updater->runtime = $this->createMock(ComposeRuntime::class);
        $this->updater->runtime->method('running')->willReturn(true);
        $this->updater->workers = $this->createStub(WorkerDeployment::class);
        $this->updater->workers->method('running')->willReturn(true);
        foreach (['write', 'config', 'dependencies', 'prepare', 'up'] as $step) {
            $this->updater->runtime->expects(self::never())->method($step);
        }
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Collector::remove($this->root);
    }

    public function testTheReleasesOwnCodeStartsItWhileTheUpdaterWaits(): void
    {
        $source = $this->checkout(<<<'PHP'
            file_put_contents($root . '/command.json', json_encode([$argv, getcwd(), $state]));
            usleep(300000);
            $save($ready());
            PHP);
        $this->updater->update('persistent', automatic: true);

        [$command, $directory, $seen] = json_decode(file_get_contents($this->store->root . '/command.json'), true);
        $handover = $seen['handover'];
        self::assertSame([$source . '/scripts/dev-environment.php', '--state-root', $this->store->root, 'start-release', '--instance', 'persistent', '--handover', $handover['id']], $command);
        self::assertSame($source, $directory);
        self::assertSame(['start', 'new', $source, false, false, true], [
            $handover['step'], $handover['revision'], $handover['source'], $handover['retained'], $handover['workers_removed'], $handover['while_enabled'],
        ]);
        self::assertSame(['preparing', 'new'], [$seen['phase'], $seen['target_revision']]);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new', null], [$saved['phase'], $saved['running_revision'], $saved['handover']]);
        $this->store->lock('persistent', blocking: false)->release();
    }

    /**
     * Whether this controller or the release's code is wrong shows only when the former controller
     * tries it as well. It takes over after three faults, so each of the two gets three tries.
     */
    public function testAReleaseWhoseCodeAcceptsNoHandoverFailsOnlyAfterTwoControllersTriedIt(): void
    {
        $builds = $this->store->directory('persistent') . '/builds';
        PrivateDirectory::prepare($builds);
        $sources = [];
        $this->builder->expects(self::exactly(6))->method('checkout')->willReturnCallback(function () use ($builds, &$sources): array {
            $sources[] = $source = $builds . '/' . bin2hex(random_bytes(16));
            rename($this->source('new', 'this is no PHP'), $source);
            return ['revision' => 'new', 'source' => $source];
        });
        foreach (range(1, 6) as $try) {
            $this->failUpdate('ended with status 255 before it accepted the handover');
            $saved = $this->store->load('persistent') ?? [];
            self::assertSame($try === 6 ? ['preparation_failed', 'new'] : ['ready', null], [$saved['phase'], $saved['failed_revision'] ?? null]);
            self::assertSame(['.', '..'], scandir($builds), 'A source that nothing was built from does not stay.');
        }
        self::assertSame('old', $saved['running_revision']);
        self::assertEquals($this->instance['release'], $saved['release']);
        self::assertStringContainsString('accepted no handover in 6 tries', $saved['failure']);
        // The same revision is not tried again.
        $this->updater->update('persistent', automatic: true);
        self::assertCount(6, $sources);
        self::assertFalse($this->handover->accepted);
    }

    /** As when the host runs out of memory during a build. */
    public function testAReleaseWhoseCodeIsKilledWhileItBuildsIsTriedAgain(): void
    {
        $this->checkout('Swoole\Process::kill(getmypid(), SIGKILL);');
        $this->failUpdate('The controller code of release new was ended by signal 9.');
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'old', null], [$saved['phase'], $saved['running_revision'], $saved['failed_revision'] ?? null]);
        self::assertStringContainsString('the next check takes it again', $saved['failure']);
        self::assertTrue($this->handover->accepted);
    }

    /** What the code of a release finds missing on the host says nothing about the release. */
    public function testAReleaseThatItsOwnCodeCouldNotTryIsTriedAgain(): void
    {
        $this->checkout('$save(["phase" => "preflight", "handover" => [...$state["handover"], "untried" => true, "error" => "An image is gone."]]); exit(1);');
        $this->failUpdate('An image is gone.');
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'old', null], [$saved['phase'], $saved['running_revision'], $saved['failed_revision'] ?? null]);
    }

    /** A host that shuts down ends the build, and after its restart nothing runs. */
    public function testAfterAStoppedBuildAndARestartOfTheHostTheSavedReleaseStartsBeforeTheNextIsBuilt(): void
    {
        $this->builder->expects(self::once())->method('checkout')->willThrowException(new CommandFailure('git was terminated.', 143));
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The stop was not reported.');
        } catch (CommandFailure) {
            self::assertSame('ready', $this->store->load('persistent')['phase']);
        }
        foreach ([[], ['phase' => 'preparing'], ['phase' => 'preparation_failed', 'failed_revision' => 'former']] as $state) {
            $this->store->save('persistent', [...$this->instance, ...$state, 'last_repair' => null]);
            $this->formerCode('if ($state["handover"]["step"] === "repair") { $fail("The frontend came back at another address."); } $save($ready());', $state);
            @unlink($this->store->root . '/steps');
            $this->lose(['app' => 'it ended', 'nginx' => 'it ended'], failed: $state['failed_revision'] ?? null);
            $this->updater->update('persistent', automatic: true);
            self::assertSame(['old:repair', 'old:start'], $this->steps());
            self::assertSame(['ready', 'old'], [$this->store->load('persistent')['phase'], $this->store->load('persistent')['running_revision']]);
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function failedStarts(): iterable
    {
        yield 'the release reports why' => ['$save(["phase" => "activating"]); $fail("The workers did not become ready.");', 'The workers did not become ready.'];
        yield 'its code breaks' => ['$save(["phase" => "quiescing"]); missing_function();', 'ended with status 255'];
    }

    #[DataProvider('failedStarts')]
    public function testTheFormerReleaseStartsAgainWithItsOwnCode(string $script, string $cause): void
    {
        $this->checkout($script);
        $this->failUpdate($cause);
        self::assertSame(['new:start', 'old:restore'], $this->steps());
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertStringContainsString($cause, $saved['failure_cause']);
    }

    public function testAFormerReleaseThatDoesNotStartEitherIsLeftToARecovery(): void
    {
        $this->formerCode('$fail("The database is gone.");');
        $this->checkout('$save(["phase" => "activating"]); $fail("The workers did not become ready.");');
        $this->failUpdate('The workers did not become ready.');
        $saved = $this->store->load('persistent');
        self::assertSame('blocked', $saved['phase']);
        self::assertStringContainsString('restarting the previous release was not confirmed', $saved['failure']);
        self::assertSame(['The previous release old did not start: The database is gone.'], $this->notices);
    }

    /** As the releases are that were prepared before there was a contract. */
    public function testThisCodeStartsAFormerReleaseThatHasNoContract(): void
    {
        $source = $this->source('old', '$save($ready());');
        unlink($source . '/packages/baander-dev-environment/resources/controller-contract.json');
        $this->former($source);
        $this->checkout('$save(["phase" => "activating"]); $fail("The workers did not become ready.");');
        $this->failUpdate('The workers did not become ready.');
        self::assertSame(['new:start'], $this->steps());
        // The Docker of this test is no daemon, so the start gets no further than its announcement.
        self::assertStringContainsString('the previous release old starts again', $this->notices[0]);
    }

    public function testAReleaseWhoseContainersAreGoneStartsAgainWithItsOwnCode(): void
    {
        $this->formerCode('file_put_contents($root . "/retained", json_encode($state["handover"]["retained"])); $save($ready());');
        $this->store->save('persistent', array_replace($this->instance, ['failed_revision' => 'new']));
        $this->updater->runtime = $this->createMock(ComposeRuntime::class);
        $this->updater->runtime->method('running')->willReturn(false);
        $this->updater->runtime->expects(self::never())->method('write');
        $this->builder->expects(self::never())->method('checkout');
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:start'], $this->steps());
        self::assertStringEqualsFile($this->store->root . '/retained', 'true');
    }

    /** The pair can end although nobody touched it, as on a host that stands still for half a minute. */
    public function testAPairThatEndedStartsAgainBesideTheWebServerThatServes(): void
    {
        $this->formerCode('file_put_contents($root . "/missing", json_encode($state["handover"]["missing"]));');
        $this->lose([], ['execution' => 'it ended at 2027-01-02T14:07:22+01:00 with status 1, {"failure":"authority_lost"}']);
        $this->updater->update('persistent', automatic: true);

        self::assertSame(['old:repair'], $this->steps());
        self::assertSame(['workers'], json_decode((string) file_get_contents($this->store->root . '/missing'), true));
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'old', ['web_ready' => true]], [$saved['phase'], $saved['running_revision'], $saved['readiness']]);
        $repair = $saved['last_repair'];
        self::assertSame(['only what was missing', 0, 'started'], [$repair['scope'], $repair['repeated'], $repair['result']]);
        self::assertStringContainsString('execution: it ended at 2027-01-02T14:07:22+01:00 with status 1, {"failure":"authority_lost"}', $repair['missing']['workers']);
        self::assertEqualsWithDelta(time(), strtotime($repair['ended_at']), 5);
        self::assertStringStartsWith('Release old runs without workers (execution: it ended at', $this->notices[0]);
        self::assertStringEndsWith('Only this starts again; the site stays up.', $this->notices[0]);
        self::assertMatchesRegularExpression('/^Started again after \d+ s: workers \(only what was missing\)\.$/', $this->notices[1]);
    }

    /** The remote can be away for the same reason as the service. */
    public function testARepairDoesNotWaitForTheRemote(): void
    {
        $this->formerCode('');
        $this->instance['repository'] = 'away';
        $this->lose(['log-agent' => 'its container is gone']);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:repair'], $this->steps());
    }

    public function testAPairThatEndsAgainAfterEachRepairWaitsLongerEachTimeWhileTheSiteIsUp(): void
    {
        $this->formerCode('');
        $this->lose([], ['control' => 'it ended']);
        $this->updater->update('persistent', automatic: true);
        foreach ([120, 600, 1800, 1800] as $index => $pause) {
            $repairs = $index + 1;
            $notices = count($this->notices);
            $this->age($pause - 30);
            $this->updater->update('persistent', automatic: true);
            $this->updater->update('persistent', automatic: true);
            self::assertCount($repairs, $this->steps(), 'Without the pause the pair would be started every minute.');
            self::assertCount($notices + 1, $this->notices, 'The journal says once that it waits.');
            $repair = $this->store->load('persistent')['last_repair'];
            self::assertSame('control: it ended', $repair['missing_again']['workers']);
            self::assertSame(strtotime($repair['ended_at']) + $pause, strtotime($repair['next_at']));
            $this->age($pause + 1);
            $this->updater->update('persistent', automatic: true);
            self::assertCount($repairs + 1, $this->steps());
            self::assertSame($repairs, $this->store->load('persistent')['last_repair']['repeated']);
        }
        // One that lasted is the first of its kind again.
        $this->age(3601);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(0, $this->store->load('persistent')['last_repair']['repeated']);
    }

    public function testANewReleaseIsNotHeldBackByTheWaitForARepair(): void
    {
        $this->lose([], ['control' => 'it ended']);
        $this->store->save('persistent', [...$this->instance, 'failed_revision' => null, 'last_repair' => ['found_at' => date(DATE_ATOM), 'missing' => ['workers' => 'it ended'],
            'scope' => 'only what was missing', 'repeated' => 2, 'ended_at' => date(DATE_ATOM), 'result' => 'started']]);
        $this->checkout('$save($ready());');
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['new:start'], $this->steps());
    }

    public function testARepairWhoseControllerWasKilledIsReportedOnceEverythingRuns(): void
    {
        $this->store->save('persistent', [...$this->instance, 'failed_revision' => 'new', 'last_repair' => ['found_at' => date(DATE_ATOM, time() - 90), 'missing' => ['workers' => 'it ended'],
            'scope' => 'only what was missing', 'repeated' => 0, 'ended_at' => null, 'result' => null]]);
        $this->updater->update('persistent', automatic: true);
        $this->updater->update('persistent', automatic: true);
        self::assertSame('started', $this->store->load('persistent')['last_repair']['result']);
        self::assertCount(1, $this->notices);
        self::assertMatchesRegularExpression('/^Started again after 9\d s: workers/', $this->notices[0]);
    }

    public function testAFailedRepairOfThePairLeavesTheSiteAlone(): void
    {
        $this->formerCode('$fail("The operator gave no answer.");');
        $this->lose([], ['control' => 'it ended']);
        $this->failUpdate('The operator gave no answer.');
        self::assertSame(['old:repair'], $this->steps());
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'old', ['web_ready' => true]], [$saved['phase'], $saved['running_revision'], $saved['readiness']]);
        self::assertSame(['failed', 'The operator gave no answer.'], [$saved['last_repair']['result'], $saved['last_repair']['failure']]);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:repair'], $this->steps(), 'The next one waits for its pause.');
    }

    public function testWithoutTheWebServerAFailedRepairStartsTheWholeRelease(): void
    {
        $this->formerCode('if ($state["handover"]["step"] === "repair") { $fail("The frontend came back at another address."); } $save($ready());');
        $this->lose(['nginx' => 'it ended']);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:repair', 'old:start'], $this->steps());
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'started', 'the whole release'], [$saved['phase'], $saved['last_repair']['result'], $saved['last_repair']['scope']]);
        self::assertMatchesRegularExpression('/^Started again after \d+ s: nginx \(the whole release\)\.$/', $this->notices[2]);
    }

    public function testTheSiteComesBackBeforeANewerReleaseIsBuilt(): void
    {
        $this->formerCode('if ($state["handover"]["step"] === "repair") { $fail("The web server did not become ready."); } $save($ready());');
        $this->lose(['app' => 'it ended']);
        $this->store->save('persistent', [...$this->instance, 'failed_revision' => null]);
        $this->builder->expects(self::never())->method('checkout');
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:repair', 'old:start'], $this->steps());
    }

    /** The saved release is complete on this host, so it waits neither for the remote nor for the pause after it was away. */
    public function testTheSavedReleaseStartsWhileTheRemoteIsAway(): void
    {
        $this->formerCode('if ($state["handover"]["step"] === "repair") { $fail("The web server did not become ready."); } $save($ready());');
        $this->lose(['app' => 'it ended']);
        $this->store->save('persistent', [...$this->instance, 'repository' => 'away', 'phase' => 'preparation_failed', 'detected_revision' => 'newer', 'next_check_at' => microtime(true) + 300]);
        $this->builder->expects(self::never())->method('checkout');
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:repair', 'old:start'], $this->steps());
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'newer', 'new'], [$saved['phase'], $saved['detected_revision'], $saved['failed_revision']]);
    }

    /** Its code would not know the step. */
    public function testAReleaseFromBeforeTheRepairStartsAsAWhole(): void
    {
        $source = $this->source('old', '$save($ready());');
        $contract = $source . '/packages/baander-dev-environment/resources/controller-contract.json';
        file_put_contents($contract, str_replace(', "repair", "rebuild"]', ']', (string) file_get_contents($contract)));
        $this->former($source);
        $this->lose(['log-agent' => 'it ended']);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:start'], $this->steps());
        self::assertSame('the whole release', $this->store->load('persistent')['last_repair']['scope']);
        self::assertStringContainsString('runs without log-agent (it ended). It has to start as a whole.', $this->notices[0]);
    }

    public function testNothingIsPutBackAfterADatabaseChange(): void
    {
        $this->checkout('$save(["phase" => "activating", "database_mutation_started" => true]); $fail("The workers did not become ready.");');
        $this->failUpdate('The workers did not become ready.');
        self::assertSame(['new:start'], $this->steps());
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
    }

    /** @return iterable<string,array{string|null}> */
    public static function otherContracts(): iterable
    {
        yield 'another number' => ['{"version": 2}'];
        yield 'a release from before the contract' => [null];
    }

    #[DataProvider('otherContracts')]
    public function testAReleaseWithAnotherContractIsRefusedWithAReason(?string $contract): void
    {
        $source = $this->checkout('$save($ready());');
        $path = $source . '/packages/baander-dev-environment/resources/controller-contract.json';
        $contract === null ? unlink($path) : file_put_contents($path, $contract);
        $this->failUpdate('Run make dev-up from a checkout of that release');
        self::assertSame([], $this->steps());
        $saved = $this->store->load('persistent');
        self::assertSame(['preparation_failed', 'old', 'new'], [$saved['phase'], $saved['running_revision'], $saved['failed_revision']]);
    }

    public function testASavedSourceThatChangedIsNotRun(): void
    {
        file_put_contents($this->instance['release']['source'] . '/scripts/dev-environment.php', '// changed', FILE_APPEND);
        $this->checkout('$save(["phase" => "activating"]); $fail("The workers did not become ready.");');
        $this->failUpdate('The workers did not become ready.');
        self::assertSame(['new:start'], $this->steps());
        self::assertStringContainsString('Materialized release source changed', $this->notices[0]);
    }

    public function testAStopDuringThePreparationLeavesTheRunningReleaseReady(): void
    {
        $this->checkout('$save(["handover" => [...$state["handover"], "declined" => true]]);');
        $this->updater->update('persistent', automatic: true);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertArrayNotHasKey('failed_revision', $saved);
    }

    /** @return iterable<string,array{\Throwable,class-string<\Throwable>}> */
    public static function faultsOfTheController(): iterable
    {
        yield 'the source cannot be written' => [new \RuntimeException('No space left on device'), HandoverFailed::class];
        yield 'its own code is wrong' => [new \TypeError('Argument #1 must be of type string'), HandoverFailed::class];
        yield 'the remote is away' => [new SourceUnavailable('network'), SourceUnavailable::class];
        yield 'a person stops it' => [new CommandFailure('git was interrupted.', 130), CommandFailure::class];
    }

    /** @param class-string<\Throwable> $reported */
    #[DataProvider('faultsOfTheController')]
    public function testAFaultOfTheDecidingControllerIsNotHeldAgainstTheRelease(\Throwable $fault, string $reported): void
    {
        $this->builder->method('checkout')->willThrowException($fault);
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The fault was not reported.');
        } catch (\RuntimeException $error) {
            self::assertInstanceOf($reported, $error);
        }
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertArrayNotHasKey('failed_revision', $saved);
        self::assertNotNull($saved['failure']);
    }

    /** @return iterable<string,array{string,string,list<string>}> */
    public static function recoveries(): iterable
    {
        yield 'it starts' => ['$save($ready());', 'new', ['new:resume']];
        yield 'it fails again' => ['$save(["phase" => "activating"]); $fail("The workers did not become ready.");', 'old', ['new:resume', 'old:restore']];
    }

    /** @param list<string> $steps */
    #[DataProvider('recoveries')]
    public function testARecoveryRunsWithTheCodeOfTheInterruptedRelease(string $script, string $running, array $steps): void
    {
        $this->interrupt($script);
        try {
            $this->updater->recover('persistent');
            self::assertSame('new', $running);
        } catch (WorkflowError $error) {
            self::assertSame('The workers did not become ready.', $error->getMessage());
        }
        self::assertSame($steps, $this->steps());
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', $running], [$saved['phase'], $saved['running_revision']]);
    }

    /** Only the code of the revision that is built anew may build it, and that can be a later one. */
    public function testARecoveryWithoutImagesStartsTheReleaseThatMasterHasNow(): void
    {
        $this->withDaemon();
        $this->lack(['fixture-app_image']);
        $this->interrupt('exit(9);');
        $source = $this->source('newer', '$save($ready());');
        $this->builder->expects(self::once())->method('checkout')->willReturn(['revision' => 'newer', 'source' => $source]);
        $this->updater->recover('persistent');
        self::assertSame(['newer:start'], $this->steps());
        self::assertSame('newer', $this->store->load('persistent')['running_revision']);
    }

    /** The next landing can be what mends the one that does not start, also after the last try of that one. */
    public function testABlockedInstanceTriesARevisionThatCameToMasterSince(): void
    {
        $record = ['revision' => 'earlier', 'attempts' => 4, 'limit' => 4, 'next_at' => null];
        $this->interrupt('exit(9);', 'earlier');
        $this->store->save('persistent', [...$this->store->load('persistent') ?? [], 'repository' => 'away', 'automatic_recovery' => $record]);
        $this->failUpdate('explicit recovery with make dev-recover');
        self::assertSame([], $this->steps());

        $source = $this->checkout('$tries = (int) @file_get_contents($root . "/tries"); file_put_contents($root . "/tries", $tries + 1); $tries === 0 ? $fail("The build failed.") : $save($ready());', times: 2);
        $this->store->save('persistent', [...$this->store->load('persistent') ?? [], 'repository' => '/disposable/remote']);
        $this->failUpdate('The build failed.');
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['blocked', 'new', 1], [$saved['phase'], $saved['automatic_recovery']['revision'], $saved['automatic_recovery']['attempts']]);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['new:start'], $this->steps(), 'The next try has its pause as well.');

        $saved['automatic_recovery']['next_at'] = date(DATE_ATOM, time() - 1);
        $this->store->save('persistent', $saved);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['new:start', 'new:start'], $this->steps());
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
        self::assertStringContainsString('It is newer than release earlier', $this->notices[0]);
        self::assertFileExists($source . '/Dockerfile');
    }

    /** `docker system prune --all` takes what no container runs from, and nobody notices before a start. */
    public function testImagesThatTheDaemonLostAreBuiltAgainWhileTheReleaseServes(): void
    {
        $this->withDaemon();
        $this->formerCode('file_put_contents($root . "/missing", json_encode($state["handover"]["missing"])); unlink($root . "/../lost");');
        $this->store->save('persistent', $this->instance = [...$this->instance, 'failed_revision' => 'new']);
        $this->lack(['fixture-tool_image']);
        $this->updater->update('persistent', automatic: true);
        self::assertSame([[], [], 1], [$this->steps(), $this->notices, $this->inspections()], 'One command looks at all images.');

        $this->lack(['fixture-tool_image', 'fixture-worker_image', 'fixture-redis_image']);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old:rebuild'], $this->steps());
        self::assertSame(['redis_image', 'worker_image'], json_decode((string) file_get_contents($this->store->root . '/missing'), true));
        self::assertStringContainsString('no longer holds redis_image (fixture-redis_image), worker_image (fixture-worker_image) of release old, which serves. It builds redis_image, worker_image again from its saved source; the site stays up.', $this->notices[0]);
        self::assertMatchesRegularExpression('/^Built again after \d+ s: redis_image, worker_image\.$/', $this->notices[1]);
        $this->updater->update('persistent', automatic: true);
        $saved = $this->store->load('persistent') ?? [];
        self::assertSame([['old:rebuild'], null, 'ready'], [$this->steps(), $saved['missing_images'], $saved['phase']]);
        self::assertCount(2, $this->notices);
    }

    /** Nothing could start again in place of a release that does not become ready. */
    public function testANewReleaseWaitsWhileTheOneThatServesLacksImages(): void
    {
        $this->withDaemon();
        $this->formerCode('$fail("The base image is gone.");');
        $this->lack(['fixture-app_image']);
        $this->store->save('persistent', $this->instance);
        foreach ([300, 900, 2700, 2700] as $try => $pause) {
            $this->updater->update('persistent', automatic: true);
            $this->updater->update('persistent', automatic: true);
            $saved = $this->store->load('persistent') ?? [];
            self::assertCount($try + 1, $this->steps(), 'Without the pause a build would run at every check.');
            self::assertSame([$try + 1, 'The base image is gone.'], [$saved['missing_images']['failures'], $saved['missing_images']['failure']]);
            self::assertEqualsWithDelta(time() + $pause, strtotime($saved['missing_images']['next_at']), 5);
            self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
            $saved['missing_images']['next_at'] = date(DATE_ATOM, time() - 1);
            $this->store->save('persistent', $saved);
        }
        self::assertStringStartsWith('Release new waits, because the Docker daemon lost app_image of release old, which serves', $saved['failure']);
        self::assertCount(1, array_filter($this->notices, static fn(string $line): bool => str_contains($line, 'new waits')));

        // A person decides to go without it, and the code of the new release has to know.
        $this->checkout('file_put_contents($root . "/without", json_encode($state["handover"]["without_fallback"])); $save($ready());');
        $this->updater->update('persistent', retry: true);
        self::assertSame(['old:rebuild', 'new:start'], array_slice($this->steps(), -2));
        self::assertStringEqualsFile($this->store->root . '/without', 'true');
    }

    /** Only the operator that started a pair can retire it, so an image that is built again does not help. */
    public function testALostOperatorOfTheRunningPairKeepsNewReleasesBackAndIsNamed(): void
    {
        $this->withDaemon();
        $this->lack(['operator-of-the-pair']);
        $this->store->save('persistent', [...$this->instance, 'workers' => ['operator_image' => 'operator-of-the-pair', 'phase' => 'ready']]);
        $this->updater->update('persistent', automatic: true);
        $this->updater->update('persistent', automatic: true);
        self::assertSame([], $this->steps());
        self::assertCount(2, $this->notices);
        self::assertStringContainsString('the operator image of the running worker pair (operator-of-the-pair)', $this->notices[0]);
        self::assertStringContainsString('run make dev-up OPTIONS=--workers-removed', $this->notices[0]);
        self::assertStringStartsWith('Release new waits', $this->notices[1]);
        self::assertStringNotContainsString('--retry', $this->notices[1], 'It could not retire the pair either.');
    }

    /** Broken code that is asked for the images has to lead to the former controller all the same. */
    public function testARebuildThatNobodyAcceptsCountsAsAFaultAndKeepsItsPause(): void
    {
        $this->withDaemon();
        $this->formerCode('');
        file_put_contents($this->instance['release']['source'] . '/scripts/dev-environment.php', 'this is no PHP');
        $this->former($this->instance['release']['source']);
        $this->lack(['fixture-app_image']);
        $this->failUpdate('before it accepted the handover');
        self::assertFalse($this->handover->accepted);
        $this->updater->update('persistent', automatic: true);
        self::assertSame(1, $this->store->load('persistent')['missing_images']['failures']);
    }

    public function testTheCodeOfAReleaseTakesOnlyTheHandoverThatIsMeantForIt(): void
    {
        $own = ReleaseHandover::ownSource();
        $handover = ['id' => 'given', 'step' => 'start', 'revision' => 'new', 'source' => $own];
        foreach ([['source' => '/another/source'], ['id' => 'older']] as $other) {
            $this->store->save('persistent', [...$this->instance, 'handover' => array_replace($handover, $other)]);
            $this->assertRefused('No controller handed a release over');
        }
        $this->store->save('persistent', [...$this->instance, 'handover' => $handover]);
        $this->assertRefused('only under the operation lock');
        $lock = $this->store->lock('persistent');
        $accepted = ReleaseHandover::accept($this->store, 'persistent', 'given')['handover'];
        self::assertEquals([...$handover, 'accepted' => ['process' => getmypid(), 'at' => $accepted['accepted']['at']]], $accepted);
        self::assertEquals($accepted, $this->store->load('persistent')['handover']);
        $lock->release();
    }

    /** Two controllers at work on one database are the worst that a killed one could leave behind. */
    public function testTheLockLastsAsLongAsTheReleasesCodeAndNoLonger(): void
    {
        $this->interrupt(<<<'PHP'
            // A container's client that lives on after the code that started it.
            exec('sleep 30 > /dev/null 2>&1 & echo $!', $client);
            file_put_contents($root . '/client', $client[0]);
            for ($tries = 0; $tries < 1000 && !is_file($root . '/end'); ++$tries) { usleep(10000); }
            PHP);
        $caller = $this->caller();
        $this->await($this->store->root . '/client');
        $this->assertEndsBy(SIGKILL, $caller);
        try {
            self::assertNull($this->store->tryLock('persistent'), 'The release was still being started.');
            touch($this->store->root . '/end');
            $client = (int) file_get_contents($this->store->root . '/client');
            $deadline = microtime(true) + 5;
            while (($lock = $this->store->tryLock('persistent')) === null && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertNotNull($lock, 'A process that the release left behind kept the lock.');
            self::assertTrue(Process::kill($client, 0), 'The process that was to outlive the release is gone.');
        } finally {
            Process::kill((int) file_get_contents($this->store->root . '/client'), SIGKILL);
        }
    }

    /** Its budget of half a second is over as well when the signal arrives. */
    public function testAStoppedControllerLetsTheReleasesCodeEndInItsOwnTime(): void
    {
        $this->interrupt(<<<'PHP'
            $stopped = false;
            Swoole\Process::signal(15, static function () use (&$stopped): void { $stopped = true; });
            touch($root . '/waiting');
            for ($tries = 0; $tries < 1000 && !$stopped; ++$tries) { Swoole\Timer::after(10, static function (): void {}); Swoole\Event::dispatch(); }
            Swoole\Process::signal(15, null);
            usleep(1000000);
            file_put_contents($root . '/ended', 'in order');
            exit(0);
            PHP);
        $caller = $this->caller();
        $this->await($this->store->root . '/waiting');
        usleep(600_000);
        $this->assertEndsBy(SIGTERM, $caller);
        self::assertSame('in order', file_get_contents($this->store->root . '/ended'));
    }

    /**
     * The release serves on the files that its own code wrote, without the given services and units.
     *
     * @param array<string,string> $services how each missing service ended
     * @param array<string,string> $units
     */
    private function lose(array $services, array $units = [], ?string $failed = 'new'): void
    {
        $compose = $this->root . '/compose.json';
        file_put_contents($compose, '{}');
        $this->instance['compose_file'] = $compose;
        $this->instance['failed_revision'] = $failed;
        $this->instance['generated_inputs'] = ['release' => $this->instance['release']['sourceDigest'], 'files' => [$compose => hash_file('sha256', $compose)]];
        $this->store->save('persistent', $this->instance);
        $this->updater->runtime = $this->createMock(ComposeRuntime::class);
        $this->updater->runtime->method('running')->willReturn($services === []);
        $this->updater->runtime->method('missing')->willReturn($services);
        foreach (['write', 'startMissing', 'up'] as $step) {
            $this->updater->runtime->expects(self::never())->method($step);
        }
        $this->updater->workers = $this->createStub(WorkerDeployment::class);
        $this->updater->workers->method('running')->willReturn($units === []);
        $this->updater->workers->method('endings')->willReturn($units);
    }

    /** Moves the last repair back in time. */
    private function age(int $seconds): void
    {
        $saved = $this->store->load('persistent') ?? [];
        $saved['last_repair']['found_at'] = $saved['last_repair']['ended_at'] = date(DATE_ATOM, time() - $seconds);
        $this->store->save('persistent', $saved);
    }

    private function assertRefused(string $reason): void
    {
        try {
            ReleaseHandover::accept($this->store, 'persistent', 'given');
            self::fail('The handover was accepted.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }

    private function failUpdate(string $reason): void
    {
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The failed start was not reported.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }

    /** @return list<string> the steps that were handed over, each as `revision:step` */
    private function steps(): array
    {
        $path = $this->store->root . '/steps';
        return is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [];
    }

    /** The next release, as the updater writes its source. */
    private function checkout(string $script, int $times = 1): string
    {
        $source = $this->source('new', $script);
        $this->builder->expects(self::exactly($times))->method('checkout')->willReturn(['revision' => 'new', 'source' => $source]);
        return $source;
    }

    /** @param array<string,mixed> $state */
    private function formerCode(string $script, array $state = []): void
    {
        $this->instance = [...$this->instance, ...$state];
        $this->former($this->source('old', $script));
    }

    private function former(string $source): void
    {
        $this->instance['release'] = [...$this->instance['release'], 'source' => $source, 'sourceDigest' => ReleaseContract::sourceDigest($source)];
        $this->store->save('persistent', $this->instance);
    }

    /** A blocked attempt of the next release, which left the database as it was. */
    private function interrupt(string $script, string $revision = 'new'): void
    {
        $this->store->save('persistent', array_replace($this->instance, [
            'phase' => 'blocked', 'running_revision' => null, 'readiness' => null,
            'prepared_release' => DevelopmentCommandExecutor::release(['revision' => $revision, 'source' => $this->source($revision, $script)], $this->instance),
        ]));
    }

    /** A stand-in for Docker that holds every image except those of `lack()`. */
    private function withDaemon(): void
    {
        $docker = $this->root . '/docker';
        file_put_contents($docker, sprintf(<<<'SH'
            #!/bin/sh
            case "$*" in *info*) echo '{"ID":"daemon"}'; exit;; *'image inspect'*) echo "$*" >> '%1$s/inspections';; esac
            status=0
            for image in "$@"; do
                if grep -qxF -- "$image" '%1$s/lost' 2>/dev/null; then echo "Error response from daemon: No such image: $image" >&2; status=1; fi
            done
            exit $status
            SH, $this->root));
        chmod($docker, 0700);
        $target = DevelopmentCommandExecutor::target($docker);
        $this->instance['docker'] = $target;
        $this->instance['release']['target'] = $target;
        $this->store->save('persistent', $this->instance);
    }

    /** @param list<string> $images */
    private function lack(array $images): void
    {
        file_put_contents($this->root . '/lost', implode("\n", $images) . "\n");
    }

    private function inspections(): int
    {
        return count((array) file($this->root . '/inspections'));
    }

    private function source(string $revision, string $script): string
    {
        $source = $this->root . '/' . $revision . '-' . bin2hex(random_bytes(4));
        $resources = '/packages/baander-dev-environment/resources';
        mkdir($source . $resources, 0700, true);
        mkdir($source . '/scripts', 0700);
        copy(dirname(__DIR__) . '/resources/controller-contract.json', $source . $resources . '/controller-contract.json');
        file_put_contents($source . '/Dockerfile', 'ARG APP_HOME');
        file_put_contents($source . '/scripts/dev-environment.php', self::PRELUDE . $script);
        return $source;
    }

    private function caller(): RunningProcess
    {
        return $this->executor->start(new ProcessSpec([PHP_BINARY, __DIR__ . '/Fixtures/release-handover-caller.php', $this->store->root, $this->root . '/caller']));
    }

    private function assertEndsBy(int $signal, RunningProcess $caller): void
    {
        Process::kill((int) file_get_contents($this->root . '/caller'), $signal);
        try {
            $this->executor->wait($caller);
            self::fail('The signal did not end the controller.');
        } catch (CommandFailure $error) {
            self::assertSame(128 + $signal, $error->getCode());
        }
    }

    private function await(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (!is_file($path) && microtime(true) < $deadline) {
            $this->executor->pump();
            usleep(10000);
        }
        self::assertFileExists($path);
    }
}
