<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\DTO\SavedPlayQueue;
use App\Activity\Application\Port\SavedPlayQueueInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;

final class SavedPlayQueueStoreTest extends TestCase
{
    private SavedPlayQueueInterface $queues;

    protected function setUp(): void
    {
        parent::setUp();
        $queues = static::getContainer()->get(SavedPlayQueueInterface::class);
        self::assertInstanceOf(SavedPlayQueueInterface::class, $queues);
        $this->queues = $queues;
    }

    public function testAMembersQueueReplacesTheirLastOneAndNobodyElses(): void
    {
        [$member, $other] = [$this->createTestUser()->getId(), $this->createTestUser()->getId()];
        [$song, $second] = [new Uuid(), new Uuid()];
        $first = new SavedPlayQueue([$song], 0, 0, 'phone', new DateTimeImmutable('2026-12-25 04:00:00.123456Z'));
        // Longer than an integer column holds: the protocol sets no bound on a position.
        $latest = new SavedPlayQueue([$second, $song, $second], 2, 5_000_000_000, 'desk', new DateTimeImmutable('2026-12-25 05:00:00Z'));

        self::assertNull($this->queues->find($member));
        $this->queues->save($member, $first);
        $this->queues->save($other, $first);
        $this->queues->save($member, $latest);

        self::assertEquals($latest, $this->queues->find($member));
        self::assertEquals($first, $this->queues->find($other));

        $this->queues->clear($member);
        self::assertNull($this->queues->find($member));
        self::assertNotNull($this->queues->find($other));
    }

    public function testAQueueEndsWithItsAccount(): void
    {
        $member = $this->createTestUser()->getId();
        $this->queues->save($member, new SavedPlayQueue([new Uuid()], 0, 0, 'phone', new DateTimeImmutable()));

        $this->entityManager->getConnection()->executeStatement('DELETE FROM users WHERE id = ?', [$member->toString()]);

        self::assertNull($this->queues->find($member));
    }
}
