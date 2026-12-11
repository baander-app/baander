<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The supervisor's observation of its own unit, published as the unit's readiness record. An
 * observation passes only when the process table and the Redis consumer registrations show
 * exactly the processes the supervisor launched: each observed PID and launch identity must be
 * the one its launch record holds. A launch or exit withdraws readiness until the next
 * observation of the new set passes.
 */
#[Exclude]
final class WorkerReadinessReporter
{
    public const float INTERVAL_SECONDS = 2.0;

    /** @var array<string,array{?int,?int}>|null Each tracked process's PID and generation when last published. */
    private ?array $launches = null;
    private float $nextObservation = 0.0;
    private bool $withdrawn = false;

    /**
     * @param Closure(int): array<string,array{pid:int,identity:array{deploymentId:string,supervisorBootId:string,workerId:string,generation:int}}> $observe
     *        One observation of the unit at a lease epoch.
     * @param Closure(): float $clock The host's monotonic clock.
     */
    public function __construct(private readonly WorkerReadinessRecord $record, private readonly Closure $observe, private readonly Closure $clock)
    {
    }

    /** Runs on each supervisor loop pass while admission holds and the unit is not draining. */
    public function tick(LeasedWorkerRuntime $runtime, ?WorkerChildProcess $native, int $epoch): void
    {
        if ($this->withdrawn) {
            return;
        }
        $launches = self::launches($runtime, $native);
        $now = ($this->clock)();
        if ($launches !== $this->launches) {
            $this->launches = $launches;
            $this->nextObservation = $now + self::INTERVAL_SECONDS;
            $this->record->publish($epoch, [], ['reason' => 'awaiting_observation'], $now);
            return;
        }
        if ($now < $this->nextObservation) {
            return;
        }
        try {
            $workers = ($this->observe)($epoch);
            if (!$runtime->isReady($workers) || !self::nativeMatches($workers, $native)) {
                throw new RuntimeException('Observed workers differ from their launch records.');
            }
            $generations = array_map(static fn (array $worker): int => $worker['identity']['generation'], $workers);
            $this->record->publish($epoch, $generations, null, ($this->clock)());
        } catch (\Throwable $error) {
            // Source location only: messages may carry connection details.
            $this->record->publish($epoch, [], ['reason' => 'observation_failed', 'error' => $error::class,
                'source' => basename($error->getFile()) . ':' . $error->getLine()], ($this->clock)());
        }
        $this->nextObservation = ($this->clock)() + self::INTERVAL_SECONDS;
    }

    /** A draining unit is not ready; the record stays so until the unit exits. */
    public function withdraw(int $epoch): void
    {
        if ($this->withdrawn || $this->launches === null) {
            return;
        }
        $this->withdrawn = true;
        $this->record->publish($epoch, [], ['reason' => 'draining'], ($this->clock)());
    }

    /** @return array<string,array{?int,?int}> */
    private static function launches(LeasedWorkerRuntime $runtime, ?WorkerChildProcess $native): array
    {
        $launches = array_map(static fn (array $worker): array => [$worker['pid'], $worker['identity']['generation'] ?? null], $runtime->snapshot());
        if ($native !== null) {
            $launches[WorkerRoles::NATIVE] = [$native->pid(), 1];
        }
        return $launches;
    }

    /**
     * The native manager runs outside the supervised set, once per unit start.
     *
     * @param array<string,array{pid:int,identity:array{deploymentId:string,supervisorBootId:string,workerId:string,generation:int}}> $workers
     */
    private static function nativeMatches(array $workers, ?WorkerChildProcess $native): bool
    {
        $observed = $workers[WorkerRoles::NATIVE] ?? null;
        return $native === null
            ? $observed === null
            : $observed !== null && $observed['pid'] === $native->pid() && $observed['identity']['generation'] === 1;
    }
}
