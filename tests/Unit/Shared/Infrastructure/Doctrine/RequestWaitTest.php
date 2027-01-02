<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\PooledDatabase;
use App\Shared\Infrastructure\Doctrine\RequestWait;
use App\Shared\Infrastructure\Swoole\AsyncSleeper;
use App\Tests\Fixtures\Transcode\PooledConnection;
use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class RequestWaitTest extends TestCase
{
    private PooledConnection $connection;
    private RequestStack $requests;
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->connection = new PooledConnection();
        $this->requests = new RequestStack();
        $this->logs = new TestHandler();
    }

    public function testARequestGivesItsConnectionBackBeforeItSleeps(): void
    {
        $this->requests->push(new Request());
        $this->sleeper()->sleep(0.0);

        self::assertSame(1, $this->connection->releases);
    }

    public function testAJobKeepsItsConnection(): void
    {
        $this->sleeper()->sleep(0.0);

        self::assertSame(0, $this->connection->releases);
    }

    public function testATransactionKeepsItsConnectionAndTheLogNamesWhoWaits(): void
    {
        $this->requests->push(new Request());
        $this->connection->isInTransaction = true;
        $this->sleeper()->sleep(0.0);

        self::assertSame(0, $this->connection->releases);
        self::assertSame([['caller' => self::class . '::' . __FUNCTION__]], array_map(static fn ($record): array => $record->context, $this->logs->getRecords()));
    }

    public function testAWaitWithUnsavedEntitiesIsAnErrorThatTheTestsRefuse(): void
    {
        $this->requests->push(new Request());
        $work = $this->createStub(UnitOfWork::class);
        $work->method('getScheduledEntityInsertions')->willReturn([new stdClass()]);
        $manager = $this->manager($work);

        $this->sleeper($manager)->sleep(0.0);

        self::assertTrue($this->logs->hasErrorThatContains('A request waits with changed entities that nobody has saved, and they are lost.'));
        self::assertSame(1, $this->connection->releases);

        $this->expectException(LogicException::class);
        $this->sleeper($manager, refusesUnsavedChanges: true)->sleep(0.0);
    }

    public function testLookingForUnsavedEntitiesNeverFailsARequest(): void
    {
        $this->requests->push(new Request());
        $work = $this->createMock(UnitOfWork::class);
        // It would run the callbacks of entities.
        $work->expects(self::never())->method('computeChangeSets');
        $work->method('getScheduledEntityInsertions')->willThrowException(new \RuntimeException('The manager is broken.'));

        $this->sleeper($this->manager($work))->sleep(0.0);

        self::assertTrue($this->logs->hasErrorThatContains('It is unknown whether a request waits with unsaved entities.'));
        self::assertSame(1, $this->connection->releases);
    }

    private function manager(UnitOfWork $work): EntityManagerInterface
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->method('getUnitOfWork')->willReturn($work);

        return $manager;
    }

    private function sleeper(?EntityManagerInterface $manager = null, bool $refusesUnsavedChanges = false): AsyncSleeper
    {
        $database = new PooledDatabase($manager ?? $this->createStub(EntityManagerInterface::class), $this->connection, new EventManager(), new Swoole());

        return new AsyncSleeper(new RequestWait($this->requests, $database, new Logger('test', [$this->logs]), $refusesUnsavedChanges));
    }
}
