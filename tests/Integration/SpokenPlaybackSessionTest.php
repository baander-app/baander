<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\UserLibraryAccessEntity;
use App\Media\Application\DTO\SpokenItem;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Session\Domain\Model\Device\Device;
use App\Session\Infrastructure\Doctrine\Repository\DeviceDoctrineRepository;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Media\InMemorySpokenItems;
use App\Tests\Fixtures\Session\PlaybackPersistenceFixture;
use App\Tests\Support\FixtureSchema;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures/Session/playback-concurrent-transfer.php';

/** A book or an episode in a playback session, against the migrated schema. */
final class SpokenPlaybackSessionTest extends TestCase
{
    private const string KIND_REFUSED = 'The destination cannot play this media kind.';

    private EntityManager $manager;
    private PlaybackCoordinator $service;
    private Uuid $member;
    private SpokenItem $book;
    private SpokenItem $foreign;
    /** @var array{kind: string, publicId: string} */
    private array $media;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $connection = PlaybackPersistenceFixture::connect('public');
        $connection->executeStatement('SET search_path TO ' . FixtureSchema::take('spoken_playback') . ', public');
        $this->manager = PlaybackPersistenceFixture::manager($connection);
        $user = new UserEntity(new PublicId(), 'Listener', new Uuid()->toString() . '@baander.app', 'unused-password');
        [$open, $closed] = [new LibraryEntity('Books', 'books', '/books', 'audiobook', 'local'), new LibraryEntity('Other books', 'other-books', '/other', 'audiobook', 'local')];
        foreach ([$user, $open, $closed] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->persist(new UserLibraryAccessEntity($user->getId(), $open, new \DateTimeImmutable()));
        $this->manager->flush();
        $this->member = $user->getId();
        $this->book = InMemorySpokenItems::book($open->getId(), ['/books/1.mp3' => 3_600_000, '/books/2.mp3' => 3_600_000]);
        $this->foreign = InMemorySpokenItems::book($closed->getId(), ['/other/1.mp3' => 3_600_000]);
        $this->media = self::media($this->book);
        $this->service = PlaybackPersistenceFixture::coordinator($this->manager, new InMemorySpokenItems($this->book, $this->foreign));
    }

    protected function tearDown(): void
    {
        if (isset($this->manager)) {
            $connection = $this->manager->getConnection();
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->manager->close();
            $connection->close();
        }
    }

    public function testADestinationWithoutTheKindRefusesATransferAndALoadAndTheSessionStaysAsItWas(): void
    {
        $speaker = $this->endpoint(['song', 'video', 'volume']);
        $before = $this->activate($speaker);

        foreach ([
            [PlaybackOperation::Control, ['action' => 'load', 'media' => $this->media, 'desiredState' => 'playing', 'rate' => 1.5]],
            [PlaybackOperation::Transfer, ['targetIncarnationId' => $speaker['incarnationId'], 'media' => $this->media]],
        ] as [$operation, $input]) {
            try {
                $this->ask($operation, $input);
                self::fail('A destination that does not name the kind must refuse it.');
            } catch (ConflictException $error) {
                self::assertSame(self::KIND_REFUSED, $error->getMessage());
            }
            self::assertSame($before, $this->snapshot());
        }

        // Nor does a book move there from a device that plays it.
        $phone = $this->endpoint(['song', 'spoken']);
        $this->play($phone, before: $speaker);
        $playing = $this->snapshot();
        try {
            $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $speaker['incarnationId']]);
            self::fail('A destination that does not name the kind must refuse it.');
        } catch (ConflictException $error) {
            self::assertSame(self::KIND_REFUSED, $error->getMessage());
        }
        self::assertSame($playing, $this->snapshot());
    }

    public function testARateThatAnotherDeviceSetsReachesThePlayingOneAndComesBackInTheSnapshot(): void
    {
        $phone = $this->endpoint(['song', 'spoken']);
        $this->play($phone, rate: 1.25);
        self::assertSame(1.25, $this->snapshot()['rate']);

        $asked = $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => 1.5]);

        // The phone has not said yet that it plays any faster.
        self::assertSame(1.25, $asked['rate']);
        self::assertNull($asked['requestResult']['outcome']);
        [$command] = $this->commands($phone);
        self::assertSame(['rate', 1.5, $this->media], [$command['type'], $command['payload']['rate'], $command['payload']['media']]);
        $answered = $this->answer($phone, $command, 'applied', ['rate' => 1.5, 'position' => 912.5]);
        self::assertSame([1.5, 912.5, 'playing', 'playing'], [$answered['rate'], $answered['position'], $answered['desiredState'], $answered['observedState']]);
        self::assertSame([], $this->commands($phone));

        // What the phone plays at says the phone itself.
        $this->observe($phone, ['observedState' => 'playing', 'position' => 1200.0, 'rate' => 2]);
        self::assertSame(2.0, $this->snapshot()['rate']);
    }

    public function testAnAnswerToARateSaysAtWhichRateItPlays(): void
    {
        $phone = $this->endpoint(['spoken']);
        $this->play($phone);
        $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => 1.5]);
        [$command] = $this->commands($phone);

        try {
            $this->answer($phone, $command, 'applied', ['position' => 5.0]);
            self::fail('An answer without the rate says nothing.');
        } catch (InvalidInputException $error) {
            self::assertSame('The rate must be 0.5 to 3 in steps of 0.05.', $error->getMessage());
        }

        $refused = $this->answer($phone, $command, 'rejected');
        self::assertSame([1.0, 'playing', 'playing'], [$refused['rate'], $refused['desiredState'], $refused['observedState']]);
    }

    public function testARateForASongIsRefused(): void
    {
        $browser = $this->endpoint(['song', 'spoken']);
        $before = $this->activate($browser);

        try {
            $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => 1.5]);
            self::fail('Music has no rate.');
        } catch (InvalidInputException $error) {
            self::assertSame('Only a book or an episode has a rate.', $error->getMessage());
        }

        self::assertSame($before, $this->snapshot());
        self::assertSame([], $this->commands($browser));
    }

    #[TestWith([1.52])]
    #[TestWith([0.45])]
    #[TestWith([3.05])]
    public function testARateBesideTheStepsIsRefused(float $rate): void
    {
        $this->play($this->endpoint(['spoken']));

        $this->expectException(InvalidInputException::class);
        $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => $rate]);
    }

    public function testARateChosenWhileNothingPlaysHoldsForTheDeviceThatContinues(): void
    {
        $this->ask(PlaybackOperation::Control, ['action' => 'load', 'media' => $this->media, 'position' => 4000.5, 'desiredState' => 'playing']);

        $retained = $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => 0.75]);

        self::assertSame([0.75, 'retained'], [$retained['rate'], $retained['requestResult']['outcome']]);
        $phone = $this->endpoint(['spoken']);
        $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $phone['incarnationId']]);
        [$prepare] = $this->commands($phone);
        self::assertSame(['prepare', 0.75, 4000.5], [$prepare['type'], $prepare['payload']['rate'], $prepare['payload']['position']]);
        $this->answer($phone, $prepare, 'prepared');
        [$start] = $this->commands($phone);
        self::assertSame(['start', 0.75], [$start['type'], $start['payload']['rate']]);
        self::assertSame(0.75, $this->answer($phone, $start, 'started')['rate']);
    }

    public function testATransferBringsABookWithItsRateAndLeavesTheMusicQueue(): void
    {
        $browser = $this->endpoint(['song', 'spoken']);
        $this->activate($browser);
        $phone = $this->endpoint(['song', 'spoken']);
        $queue = $this->snapshot()['queue'];

        $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $phone['incarnationId'], 'media' => $this->media, 'position' => 60.0, 'rate' => 1.8]);
        $this->answer($phone, $this->commands($phone)[0], 'prepared');
        // The browser hands over what it plays itself, and that has no rate.
        [$quiesce] = $this->commands($browser);
        self::assertSame(['quiesce', 1.0], [$quiesce['type'], $quiesce['payload']['rate']]);
        $this->answer($browser, $quiesce, 'quiesced', ['position' => 0.0]);
        $started = $this->answer($phone, $this->commands($phone)[0], 'started');

        self::assertSame([$this->media, 1.8, 60.0, $queue], [$started['media'], $started['rate'], $started['position'], $started['queue']]);
    }

    public function testAMemberWithoutAccessToTheLibraryCannotLoadItsBook(): void
    {
        $before = $this->activate($this->endpoint(['song', 'spoken']));
        foreach ([self::media($this->foreign), ['kind' => 'spoken', 'publicId' => new PublicId()->toString()]] as $media) {
            foreach ([
                [PlaybackOperation::Control, ['action' => 'load', 'media' => $media]],
                [PlaybackOperation::Transfer, ['targetIncarnationId' => $before['activeIncarnationId'], 'media' => $media]],
            ] as [$operation, $input]) {
                try {
                    $this->ask($operation, $input);
                    self::fail('A library that is not open must refuse its books.');
                } catch (ConflictException $error) {
                    self::assertSame('Playback media is unavailable.', $error->getMessage());
                }
            }
        }

        self::assertSame($before, $this->snapshot());
    }

    public function testAnUnansweredRateNeitherStopsTheBookNorKeepsAPausedDeviceThatHasGone(): void
    {
        $phone = $this->endpoint(['spoken']);
        $this->play($phone);
        $this->ask(PlaybackOperation::Control, ['action' => 'pause']);
        $this->answer($phone, $this->commands($phone)[0], 'paused', ['position' => 30.0]);
        $this->ask(PlaybackOperation::Control, ['action' => 'rate', 'rate' => 2.0]);
        self::assertCount(1, $this->commands($phone));
        $database = $this->manager->getConnection();
        $database->executeStatement("UPDATE playback_commands SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE acknowledged_at IS NULL");

        $expired = $this->snapshot();
        self::assertSame(['paused', 'paused', 1.0], [$expired['desiredState'], $expired['observedState'], $expired['rate']]);
        self::assertSame([], $this->commands($phone));

        $database->executeStatement("UPDATE playback_destination_incarnations SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second'");
        $released = $this->snapshot();
        self::assertSame([null, 30.0, $this->media], [$released['activeIncarnationId'], $released['position'], $released['media']]);
    }

    public function testAStoredSessionAndACommandWithoutARateReadAsRateOne(): void
    {
        $phone = $this->endpoint(['spoken']);
        $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $phone['incarnationId'], 'media' => $this->media]);
        $this->manager->getConnection()->executeStatement("UPDATE playback_commands SET payload = payload - 'rate'");
        $this->answer($phone, $this->commands($phone)[0], 'prepared');
        $this->manager->getConnection()->executeStatement("UPDATE playback_commands SET payload = payload - 'rate'");

        self::assertSame(1.0, $this->answer($phone, $this->commands($phone)[0], 'started')['rate']);
    }

    /** @return array{kind: string, publicId: string} */
    private static function media(SpokenItem $item): array
    {
        return ['kind' => 'spoken', 'publicId' => $item->publicId->toString()];
    }

    /**
     * @param list<string> $capabilities
     * @return array<string, mixed>
     */
    private function endpoint(array $capabilities): array
    {
        $device = new Uuid();
        new DeviceDoctrineRepository($this->manager)->save(Device::create($this->member, $device, 'Phone'));

        return $this->service->execute($this->member, PlaybackOperation::Endpoint, [
            'deviceId' => $device->toString(), 'endpointId' => new Uuid()->toString(), 'capabilities' => $capabilities,
        ])['endpoint'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function ask(PlaybackOperation $operation, array $input): array
    {
        return $this->service->execute($this->member, $operation, $input + [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $this->snapshot()['revision'],
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return $this->service->execute($this->member, PlaybackOperation::Snapshot, []);
    }

    /**
     * @param array<string, mixed> $endpoint
     * @return list<array<string, mixed>>
     */
    private function commands(array $endpoint): array
    {
        return $this->service->execute($this->member, PlaybackOperation::Snapshot, ['incarnationId' => $endpoint['incarnationId']], $endpoint['capability'])['commands'];
    }

    /**
     * @param array<string, mixed> $endpoint
     * @param array<string, mixed> $command
     * @param array<string, mixed> $observed
     * @return array<string, mixed>
     */
    private function answer(array $endpoint, array $command, string $outcome, array $observed = []): array
    {
        return $this->service->execute($this->member, PlaybackOperation::Acknowledge, $observed + [
            'commandId' => $command['id'], 'attemptId' => $command['attemptId'], 'revision' => $command['revision'],
            'incarnationId' => $endpoint['incarnationId'], 'epoch' => $command['epoch'], 'outcome' => $outcome,
        ], $endpoint['capability']);
    }

    /**
     * @param array<string, mixed> $endpoint
     * @param array<string, mixed> $observed
     */
    private function observe(array $endpoint, array $observed): void
    {
        $this->service->execute($this->member, PlaybackOperation::Observe, $observed + [
            'incarnationId' => $endpoint['incarnationId'], 'expectedRevision' => $this->snapshot()['revision'],
        ], $endpoint['capability']);
    }

    /**
     * Makes the endpoint the runner of a session without media.
     *
     * @param array<string, mixed> $endpoint
     * @return array<string, mixed>
     */
    private function activate(array $endpoint): array
    {
        $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $endpoint['incarnationId']]);
        $this->answer($endpoint, $this->commands($endpoint)[0], 'prepared');
        $this->answer($endpoint, $this->commands($endpoint)[0], 'started');

        return $this->snapshot();
    }

    /**
     * Plays the book on the endpoint, and has the earlier runner pause.
     *
     * @param array<string, mixed>      $endpoint
     * @param array<string, mixed>|null $before
     */
    private function play(array $endpoint, float $rate = 1.0, ?array $before = null): void
    {
        $this->ask(PlaybackOperation::Transfer, ['targetIncarnationId' => $endpoint['incarnationId'], 'media' => $this->media, 'rate' => $rate]);
        $this->answer($endpoint, $this->commands($endpoint)[0], 'prepared');
        if ($before !== null) {
            $this->answer($before, $this->commands($before)[0], 'quiesced', ['position' => 0.0]);
        }
        $this->answer($endpoint, $this->commands($endpoint)[0], 'started');
    }
}
