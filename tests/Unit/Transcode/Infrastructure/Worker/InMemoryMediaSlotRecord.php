<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\Worker\MediaSlotHolder;
use App\Transcode\Infrastructure\Worker\MediaSlotRecordInterface;

/** The slot record over arrays: it keeps every write the runner tried and answers as told. */
final class InMemoryMediaSlotRecord implements MediaSlotRecordInterface
{
    /** @var list<list<MediaSlotHolder>> every set the runner tried to write, in order */
    public array $writes = [];
    /** @var list<bool> the answers to the next writes; a write past them is taken */
    public array $answers = [];
    /** Thrown by the next write, as a constraint violation is. */
    public ?\Throwable $violation = null;
    public int $removals = 0;
    public ?\Throwable $removalFailure = null;

    public function removeOtherLaunches(): void
    {
        if ($this->removalFailure !== null) {
            throw $this->removalFailure;
        }
        ++$this->removals;
    }

    public function sync(array $holders): bool
    {
        $this->writes[] = $holders;
        if ($this->violation !== null) {
            [$violation, $this->violation] = [$this->violation, null];

            throw $violation;
        }

        return array_shift($this->answers) ?? true;
    }

    /** @return list<array{string, string, ?string, ?string, ?int}> the holders of one write as kind, key, session, client and generation, sorted */
    public function write(int $index): array
    {
        $holders = array_map(
            static fn (MediaSlotHolder $holder): array => [$holder->kind, $holder->key, $holder->sessionId, $holder->clientId, $holder->clientGeneration],
            $this->writes[$index] ?? throw new \LogicException('No write ' . $index . '.'),
        );
        sort($holders);

        return $holders;
    }
}
