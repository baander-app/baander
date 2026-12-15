<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use Closure;
use LogicException;

/** The worker's side of one claimed session, recording every write. */
final class InMemoryDiscMenuSessionStore implements DiscMenuSessionStoreInterface
{
    /** @var list<array{status: DiscMenuStatus, state: DiscMenuState, forwarded: int}> */
    public array $published = [];

    /** @var array{status: DiscMenuStatus, state: DiscMenuState}|null */
    public ?array $finished = null;

    public int $renewals = 0;
    public bool $renewal = true;
    public bool $publishAccepted = true;

    /** @var list<array{input: DiscMenuInput, release: Closure(self): bool}> */
    private array $inputs = [];

    /** @var Closure(DiscMenuStatus, DiscMenuState): void|null */
    private ?Closure $onPublish = null;

    /** @param Closure(self): bool $release when the owner sends the command, judged from what was published */
    public function queue(int $sequence, string $command, Closure $release): void
    {
        $this->inputs[] = ['input' => new DiscMenuInput($sequence, $command), 'release' => $release];
    }

    /** @param Closure(DiscMenuStatus, DiscMenuState): void $onPublish */
    public function onPublish(Closure $onPublish): void
    {
        $this->onPublish = $onPublish;
    }

    /** @return list<int> */
    public function readySequences(): array
    {
        $last = $this->published[array_key_last($this->published) ?? -1] ?? null;
        if ($last === null) {
            return [];
        }
        $ready = array_filter($last['state']->presentations, static fn ($presentation): bool => $presentation->ready);

        return array_values(array_map(static fn ($presentation): int => $presentation->sequence, $ready));
    }

    /** The status of the newest publish, or null before the first. */
    public function lastStatus(): ?DiscMenuStatus
    {
        return $this->published[array_key_last($this->published) ?? -1]['status'] ?? null;
    }

    /** The title of the newest publish. */
    public function lastTitle(): ?DiscMenuTitle
    {
        return $this->published[array_key_last($this->published) ?? -1]['state']->title ?? null;
    }

    public function open(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, PublicId $videoPublicId): DiscMenuSessionView
    {
        throw new LogicException('The worker never opens a session.');
    }

    public function read(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): ?DiscMenuSessionView
    {
        throw new LogicException('The worker never reads a session as its owner.');
    }

    public function changedSince(array $watched): array
    {
        throw new LogicException('The worker never watches a session for its player.');
    }

    public function queueInput(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, DiscMenuControl $control): ?DiscMenuSessionView
    {
        throw new LogicException('The worker never queues input.');
    }

    public function close(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): void
    {
        throw new LogicException('The worker never closes a session as its owner.');
    }

    public function retainingFiles(array $sessionIds): array
    {
        throw new LogicException('The worker never sweeps session files.');
    }

    public function pending(int $limit): array
    {
        return [];
    }

    public function claim(Uuid $sessionId, string $workerToken, int $leaseSeconds): ?DiscMenuSessionClaim
    {
        throw new LogicException('The executor receives its claim.');
    }

    public function renew(DiscMenuSessionClaim $claim, int $leaseSeconds, int $clientSilenceSeconds): bool
    {
        ++$this->renewals;

        return $this->renewal;
    }

    public function inputsAfter(DiscMenuSessionClaim $claim, int $sequence): array
    {
        $released = array_filter(
            $this->inputs,
            fn (array $queued): bool => $queued['input']->sequence > $sequence && ($queued['release'])($this),
        );

        return array_values(array_map(static fn (array $queued): DiscMenuInput => $queued['input'], $released));
    }

    public function publish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state, int $forwardedInputSequence): bool
    {
        $this->published[] = ['status' => $status, 'state' => $state, 'forwarded' => $forwardedInputSequence];
        if ($this->onPublish !== null) {
            ($this->onPublish)($status, $state);
        }

        return $this->publishAccepted;
    }

    public function finish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state): void
    {
        if ($this->finished !== null) {
            throw new LogicException('A session finishes once.');
        }
        $this->finished = ['status' => $status, 'state' => $state];
    }

    public function failLapsedSessions(int $limit): int
    {
        throw new LogicException('The worker never sweeps sessions.');
    }

    public function deleteFinal(int $limit): int
    {
        throw new LogicException('The worker never deletes sessions.');
    }
}
