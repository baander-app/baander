<?php

declare(strict_types=1);

namespace App\Scheduler\Infrastructure\Doctrine;

use App\Scheduler\Application\DTO\SchedulerOccurrence;
use App\Scheduler\Application\Exception\ManualOccurrencesBusy;
use App\Scheduler\Application\Port\SchedulerManualOccurrenceRecorderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use Closure;
use Doctrine\DBAL\Connection;
use RuntimeException;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Records each manual request on a connection of its own, which ends with the call. The requests of a web
 * worker overlap, and on a shared connection one would send its statements into the transaction of another.
 * They take turns, so a worker never holds more than one of the few control connections for them.
 */
#[Exclude]
final readonly class PerCallManualOccurrenceRecorder implements SchedulerManualOccurrenceRecorderInterface
{
    private const float WAIT_SECONDS = 5.0;

    private ChannelMutex $turn;

    /** @param Closure(): Connection $connect opens an idle autocommit connection */
    public function __construct(private Closure $connect, float $waitSeconds = self::WAIT_SECONDS)
    {
        $this->turn = new ChannelMutex(acquireTimeout: $waitSeconds);
    }

    public static function fromDsn(#[\SensitiveParameter] string $databaseUrl): self
    {
        if ($databaseUrl === '' || str_contains($databaseUrl, "\0")) {
            throw new \InvalidArgumentException('Scheduler manual recording requires an explicit database URL.');
        }

        return new self(static fn (): Connection => DedicatedConnectionFactory::fromUrl($databaseUrl));
    }

    public function recordByPublicId(PublicId $jobPublicId, Uuid $requestId): ?SchedulerOccurrence
    {
        return $this->call(static fn (DoctrineSchedulerManualOccurrenceRecorder $recorder): ?SchedulerOccurrence => $recorder->recordByPublicId($jobPublicId, $requestId));
    }

    public function record(Uuid $jobId, Uuid $requestId): ?SchedulerOccurrence
    {
        return $this->call(static fn (DoctrineSchedulerManualOccurrenceRecorder $recorder): ?SchedulerOccurrence => $recorder->record($jobId, $requestId));
    }

    /** @param Closure(DoctrineSchedulerManualOccurrenceRecorder): ?SchedulerOccurrence $record */
    private function call(Closure $record): ?SchedulerOccurrence
    {
        try {
            $this->turn->acquire();
        } catch (RuntimeException $timeout) {
            throw new ManualOccurrencesBusy($timeout);
        }
        try {
            $connection = ($this->connect)();
            try {
                return $record(new DoctrineSchedulerManualOccurrenceRecorder($connection));
            } finally {
                $connection->close();
            }
        } finally {
            $this->turn->release();
        }
    }
}
