<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\State\ReleaseContract;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\FileLock;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\DeadlineExecutor;
use Baander\Process\Execution\ProcessSpec;

/**
 * Has a step of a release done by the controller code in that release's own source, which alone
 * knows how its images are started. The two meet in the command below, the operation lock and the
 * saved record; `resources/controller-contract.json` has the number of that contract.
 */
final class ReleaseHandover
{
    public const string COMMAND = 'start-release';
    /** Builds the release, or takes the saved one that serves, and activates it. */
    public const string START = 'start';
    /** Goes on with a prepared release whose activation was interrupted. */
    public const string RESUME = 'resume';
    /** Starts the release that served, after the activation of another one failed. */
    public const string RESTORE = 'restore';
    /** Starts what ended of the release that serves, and leaves the rest of it running. */
    public const string REPAIR = 'repair';

    /** Builds images of the release that serves again, which left the daemon, and stops nothing. */
    public const string REBUILD = 'rebuild';

    private const string CONTRACT = '/packages/baander-dev-environment/resources/controller-contract.json';
    /** The descriptor at which `hold-lock.sh` expects the lock. */
    private const int LOCK_DESCRIPTOR = 9;

    /** Whether the code of a release accepted a handover of this object. */
    public private(set) bool $accepted = false;

    public function __construct(private readonly InstanceStateStore $store, private readonly CommandExecutor $runner) {}

    /** Whether the controller code in a source tree keeps the contract of this code. */
    public static function shares(?string $source): bool
    {
        return $source !== null && is_file($source . self::CONTRACT)
            && AtomicFile::readJson($source . self::CONTRACT)['version'] === AtomicFile::readJson(self::ownSource() . self::CONTRACT)['version'];
    }

    /** Whether the code in a source tree can be handed the step; a release can be older than the step. */
    public static function offers(?string $source, string $step): bool
    {
        return $source !== null && self::shares($source) && in_array($step, AtomicFile::readJson($source . self::CONTRACT)['steps'] ?? [], true);
    }

    /**
     * Returns when the step has ended, with the record as the release's code left it.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release with its revision and source, and its source digest once it was prepared
     * @param array<string,mixed> $details what the step needs besides the release
     * @return bool false when the instance was stopped before the release started
     * @throws HandoverFailed when the release's code was not started, or ended before it accepted the handover
     * @throws ReleaseNotTried when a signal ended that code, or what it needs besides the release was missing
     */
    public function run(array &$instance, FileLock $lock, string $step, array $release, array $details = []): bool
    {
        ['revision' => $revision, 'source' => $source] = $release;
        if (!self::shares($source)) {
            throw new WorkflowError('Release ' . $revision . ' needs another development controller than this one. Run make dev-up from a checkout of that release.');
        }
        if (isset($release['sourceDigest']) && !hash_equals($release['sourceDigest'], ReleaseContract::sourceDigest($source))) {
            throw new WorkflowError('Materialized release source changed; preserve and restore the recorded release inputs.');
        }
        $id = bin2hex(random_bytes(16));
        $instance['handover'] = ['id' => $id, 'step' => $step, 'revision' => $revision, 'source' => $source, ...$details];
        $this->store->save($instance['id'], $instance);
        $command = new ProcessSpec(
            [
                'bash', dirname(__DIR__, 2) . '/resources/hold-lock.sh',
                PHP_BINARY, $source . '/scripts/dev-environment.php', '--state-root', $this->store->root,
                self::COMMAND, '--instance', $instance['id'], '--handover', $id,
            ],
            cwd: $source,
            passthrough: true,
            processGroup: true,
            // It can be migrating the database: a signal asks it to end, and nothing kills it.
            terminationGrace: PHP_INT_MAX,
            descriptors: [self::LOCK_DESCRIPTOR => $lock->stream()],
        );
        $run = fn(): int => $this->runner->run($command, new CompletionPolicy(null))->exitCode;
        $status = null;
        $failure = null;
        try {
            $status = $this->runner instanceof DeadlineExecutor ? $this->runner->outsideDeadline($run) : $run();
        } catch (CommandFailure $failure) {
        } catch (\Throwable $error) {
            $failure = new HandoverFailed('The controller code of release ' . $revision . ' was not started: ' . $error->getMessage(), previous: $error);
        }
        $instance = $this->store->load($instance['id']) ?? throw new WorkflowError('Development instance state disappeared; retain recovery artifacts.');
        $report = $instance['handover'] ?? [];
        $instance['handover'] = null;
        $this->store->save($instance['id'], $instance);
        $accepted = isset($report['accepted']);
        $this->accepted = $this->accepted || $accepted;
        if ($failure !== null) {
            throw $failure;
        }
        $code = 'The controller code of release ' . $revision;
        if (!$accepted) {
            throw new HandoverFailed($code . ' ended with status ' . $status . ' before it accepted the handover; its output has the reason.', started: true);
        }
        if ($status !== 0) {
            // A shell reports a command that a signal ended with 128 and the signal's number.
            $signal = !isset($report['error']) && $status > 128 && $status <= 128 + 64 ? $status - 128 : null;
            $reason = $report['error'] ?? ($signal === null ? $code . ' ended with status ' . $status . ' and recorded no reason; its output has one.' : $code . ' was ended by signal ' . $signal . '.');
            throw $signal !== null || ($report['untried'] ?? false) ? new ReleaseNotTried($reason) : new WorkflowError($reason, $status);
        }
        return !($report['declined'] ?? false);
    }

    /**
     * Accepts the handover that the caller of this process saved, for the code that it names, and
     * returns the record. The entry `accepted` tells the caller that this code works as far as
     * here, so a later failure is the release's own, and it names the process that does the step.
     *
     * @return array<string,mixed>
     */
    public static function accept(InstanceStateStore $store, string $identity, string $id): array
    {
        $instance = $store->load($identity);
        $handover = $instance['handover'] ?? null;
        if ($instance === null || ($handover['id'] ?? null) !== $id || $handover['source'] !== self::ownSource()) {
            throw new WorkflowError('No controller handed a release over to this code.');
        }
        $free = $store->tryLock($identity);
        if ($free !== null) {
            $free->release();
            throw new WorkflowError('A release starts only under the operation lock of the controller that handed it over.');
        }
        $instance['handover']['accepted'] = ['process' => getmypid(), 'at' => date(DATE_ATOM)];
        $store->save($identity, $instance);
        return $instance;
    }

    /** The tree that this code runs from. */
    public static function ownSource(): string
    {
        return dirname(__DIR__, 4);
    }
}
