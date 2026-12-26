<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Session\Domain\Model\Device\Device;
use App\Session\Infrastructure\Doctrine\PlaybackClientPresence;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\Repository\DeviceDoctrineRepository;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\StaleTranscodeSessionExpiry;
use App\Transcode\Application\Service\TranscodeSessionControl;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeJobRepository;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeSessionRepository;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Transcode\TranscodeJobService;
use App\Transcode\Infrastructure\Transcode\TranscodeSessionService;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The minute sweep reads every active session's client and execution in a fixed number of
 * statements; only a session it ends costs statements of its own.
 */
final class StaleSessionExpiryStatementsTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private bool $recording = false;
    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires fully migrated disposable PostgreSQL.');
        }
        $initial = ArtistImportIdentityRace::connect('public');
        $logger = new class ($this->record(...)) extends AbstractLogger {
            public function __construct(private readonly \Closure $record) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (isset($context['sql']) && is_string($context['sql'])) {
                    ($this->record)($context['sql']);
                }
            }
        };
        $configuration = new Configuration();
        $configuration->setMiddlewares([...$initial->getConfiguration()->getMiddlewares(), new Middleware($logger)]);
        $parameters = $initial->getParams();
        $initial->close();
        $this->connection = RecordedConnection::open($parameters, $configuration);
        $this->manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->close();
        }
    }

    public function testTheSweepReadsAnyNumberOfSessionsInTheSameStatements(): void
    {
        $owner = Uuid::generate();
        $this->manager->persist(new UserEntity(new PublicId(), 'Expiry statements owner', $owner->toString() . '@baander.app', 'unused-test-password', $owner));
        $video = new VideoEntity(new PublicId(), '/media/expiry-statements.mkv', bin2hex(random_bytes(16)));
        $this->manager->persist($video);
        $this->manager->flush();
        $device = Uuid::generate();
        new DeviceDoctrineRepository($this->manager)->save(Device::create($owner, $device, 'Browser'));
        $transaction = new class ($this->connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}

            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn (): mixed => $operation());
            }
        };
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $runtime = new TranscodeRuntimeState($this->connection, $transaction);
        $jobService = new TranscodeJobService($jobs, $this->createStub(TranscodeStoragePortInterface::class), new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $control = new TranscodeSessionControl($sessions, $runtime, $jobService, $transaction);
        $expiry = new StaleTranscodeSessionExpiry(
            new TranscodeSessionService($sessions, $control),
            $control,
            new NativeClock(),
            new NullLogger(),
            $jobService,
            new PlaybackClientPresence($this->manager),
        );
        $store = new PlaybackStore($this->manager);
        $play = function (string $kind) use ($owner, $device, $video, $jobs, $sessions, $runtime, $store): Uuid {
            $tab = Uuid::generate()->toString();
            $this->connection->transactional(static function () use ($store, $owner, $device, $tab): void {
                $store->lockSession($owner->toString());
                $store->register($owner->toString(), ['deviceId' => $device->toString(), 'endpointId' => $tab]);
            });
            $job = TranscodeJob::create($video->getId(), QualityTier::p720(), '/fixture/expiry/' . $tab, $owner, requestId: $tab);
            $job->attachSession();
            $job->markInProgress();
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video->getId(), AudioProfile::streamingStereo());
            $session->markPreparing();
            $session->markActive();
            $sessions->save($session);
            $this->connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), $tab, new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 0.0)));
            if ($kind !== 'present') {
                // The tab closed: its registration lapsed long before the sweep's clock.
                $this->connection->executeStatement(
                    "UPDATE playback_destination_incarnations i SET expires_at = now() - interval '10 minutes'"
                    . ' FROM playback_destinations d WHERE d.id = i.destination_id AND d.endpoint_id = :tab',
                    ['tab' => $tab],
                );
            }
            if ($kind === 'finished' || $kind === 'finished-idle') {
                $this->connection->executeStatement("UPDATE transcode_runtime_state SET outcome = 'complete' WHERE job_id = :job", ['job' => $job->getId()->toString()]);
            }
            if ($kind === 'finished-idle') {
                $this->connection->executeStatement("UPDATE transcode_sessions SET updated_at = now() - interval '2 days' WHERE id = :id", ['id' => $session->getId()->toString()]);
            }

            return $session->getId();
        };
        // Each round adds two sessions the sweep ends, one whose tab left and a finished presentation
        // untouched for days, and sessions it keeps: tabs still playing, and finished presentations
        // whose tabs left lately.
        $round = function (int $kept) use ($play, $expiry): array {
            $leaving = [$play('gone'), $play('finished-idle')];
            foreach (['present', 'finished'] as $kind) {
                for ($index = 0; $index < $kept; ++$index) {
                    $play($kind);
                }
            }
            $this->manager->clear();
            $this->statements = [];
            $this->recording = true;
            $expired = $expiry->expire();
            $this->recording = false;

            return [$leaving, $expired, $this->statements];
        };

        [$firstLeaving, $firstExpired, $first] = $round(2);
        [$secondLeaving, $secondExpired, $second] = $round(16);

        self::assertSame([2, 2], [$firstExpired, $secondExpired]);
        $this->manager->clear();
        foreach ([...$firstLeaving, ...$secondLeaving] as $left) {
            self::assertSame(SessionState::Cancelled, $sessions->findByUuid($left)?->getSessionState());
        }
        self::assertCount(
            count($first),
            $second,
            sprintf("A sweep over 4 kept sessions ran %d statements, over 36 it ran %d:\n%s", count($first), count($second), implode("\n", $second)),
        );
    }

    private function record(string $sql): void
    {
        if ($this->recording) {
            $this->statements[] = $sql;
        }
    }
}
