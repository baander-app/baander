<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Domain\ValueObject\AacImplementation;

interface AudioRenditionRuntimePort
{
    public function admit(AudioRenditionInput $input): AudioRenditionRuntimeSnapshot;
    /**
     * Queue work that nobody waits for in this request, or join it when it is unfinished.
     *
     * @param ?Uuid $member for a conversion that counts among the few unfinished ones that a member may have;
     *                      one of theirs that nobody asks for any more makes way
     * @param ?int  $ended  the generation that the caller saw complete or failed, which this queues again
     * @return bool false when the member has as many as one may have
     */
    public function enqueue(AudioRenditionInput $input, ?Uuid $member = null, ?int $ended = null): bool;
    public function find(string $key): ?AudioRenditionRuntimeSnapshot;
    /** Like find(), and says that somebody still waits for the work, which decides about its place in the queue. */
    public function watch(string $key): ?AudioRenditionRuntimeSnapshot;
    /** Forget the queued work that nobody has asked for within the last hour. */
    public function removeAbandoned(): void;
    /**
     * Includes pending and expired running work, independently of notifications: first what somebody still waits
     * for, in the order in which it was queued, then what was left, the latest first.
     * @return list<AudioRenditionRuntimeSnapshot>
     */
    public function pending(int $limit = 100): array;
    public function claim(string $key, MediaWorkerIdentity $worker, int $leaseSeconds = 15): ?AudioRenditionClaim;
    public function renew(AudioRenditionClaim $claim, int $leaseSeconds = 15): bool;
    /** Called only after acquiring the canonical filesystem lock nonblocking, outside a transaction. */
    public function start(AudioRenditionClaim $claim, string $partialPath, string $finalPath): bool;
    /**
     * Hold the live claim while atomically renaming its generation-local output and completing publication.
     * Encoding and waits must finish before entering the callback.
     * @param callable(): void $operation
     */
    public function withOwnership(AudioRenditionClaim $claim, callable $operation): bool;
    public function complete(AudioRenditionClaim $claim): bool;
    /** Reopen the observed completed generation after the caller verifies its accepted file is absent. */
    public function resetCompleted(string $key, int $generation): bool;
    /** Record the failure, and the AAC implementation the failed encode used when it used one. */
    public function fail(AudioRenditionClaim $claim, string $error, ?AacImplementation $aacImplementation = null): bool;
    /**
     * Reopen the observed failed generation when it failed under an AAC implementation other than
     * the current one, so switching the implementation setting retries it. A failure that recorded
     * no implementation stays failed.
     */
    public function resetFailed(string $key, int $generation, AacImplementation $current): bool;
    /**
     * Record a refusal: a failure under no AAC implementation that the next request for the
     * rendition retries, whatever the setting.
     */
    public function refuse(AudioRenditionClaim $claim, string $error): bool;
    /** Reopen the observed generation of a refusal. */
    public function resetRefused(string $key, int $generation): bool;
    public function defer(AudioRenditionClaim $claim): bool;
}
