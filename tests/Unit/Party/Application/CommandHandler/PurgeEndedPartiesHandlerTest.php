<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\PurgeEndedPartiesCommand;
use App\Party\Application\CommandHandler\PurgeEndedPartiesHandler;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use PHPUnit\Framework\TestCase;

/**
 * The purge deletes the parties that ended 30 days ago or longer in bounded batches, and an
 * operator's cancellation stops it between two batches. The repository here holds a count of
 * such parties and deletes up to a batch of them per call.
 */
final class PurgeEndedPartiesHandlerTest extends TestCase
{
    private int $remaining = 0;

    /** @var list<array{int, int}> the days and limit of each purge call */
    private array $calls = [];

    private int $checks = 0;

    private ?int $cancelAtCheck = null;

    public function testItDeletesBatchAfterBatchUntilNoPartyIsLeft(): void
    {
        $this->remaining = 2 * PurgeEndedPartiesHandler::BATCH + 37;

        self::assertSame(
            sprintf('Deleted %d parties that ended 30 or more days ago.', 2 * PurgeEndedPartiesHandler::BATCH + 37),
            $this->handler()(new PurgeEndedPartiesCommand()),
        );

        self::assertSame(0, $this->remaining);
        self::assertSame(array_fill(0, 3, [30, PurgeEndedPartiesHandler::BATCH]), $this->calls);
        self::assertSame(3, $this->checks, 'Each batch passes the cancellation checkpoint first.');
    }

    public function testAFullLastBatchTakesOneMoreCallThatFindsNothing(): void
    {
        $this->remaining = PurgeEndedPartiesHandler::BATCH;

        self::assertSame(
            sprintf('Deleted %d parties that ended 30 or more days ago.', PurgeEndedPartiesHandler::BATCH),
            $this->handler()(new PurgeEndedPartiesCommand()),
        );

        self::assertCount(2, $this->calls);
    }

    public function testARunWithNothingToDeleteSaysSo(): void
    {
        self::assertSame('Deleted 0 parties that ended 30 or more days ago.', $this->handler()(new PurgeEndedPartiesCommand()));
        self::assertCount(1, $this->calls);
    }

    public function testOnePartyIsNamedInTheSingular(): void
    {
        $this->remaining = 1;

        self::assertSame('Deleted 1 party that ended 30 or more days ago.', $this->handler()(new PurgeEndedPartiesCommand()));
    }

    public function testACancelledRunStopsBeforeItsNextBatch(): void
    {
        $this->remaining = 3 * PurgeEndedPartiesHandler::BATCH;
        $this->cancelAtCheck = 2;

        try {
            $this->handler()(new PurgeEndedPartiesCommand());
            self::fail('The cancelled purge went on.');
        } catch (JobCancelledException) {
        }

        self::assertCount(1, $this->calls);
        self::assertSame(2 * PurgeEndedPartiesHandler::BATCH, $this->remaining);
    }

    private function handler(): PurgeEndedPartiesHandler
    {
        $sessions = $this->createStub(SyncedPartySessionRepositoryInterface::class);
        $sessions->method('purgeEnded')->willReturnCallback(function (int $days, int $limit): int {
            $this->calls[] = [$days, $limit];
            $deleted = min($limit, $this->remaining);
            $this->remaining -= $deleted;

            return $deleted;
        });
        $checkpoint = $this->createStub(JobCancellationCheckpointInterface::class);
        $checkpoint->method('check')->willReturnCallback(function (): void {
            if (++$this->checks === $this->cancelAtCheck) {
                throw JobCancelledException::forJob('purge-job');
            }
        });

        return new PurgeEndedPartiesHandler($sessions, $checkpoint);
    }
}
