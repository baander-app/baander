<?php

declare(strict_types=1);

namespace App\Tests\Functional\Radio;

use App\Radio\Application\Command\SyncCountryStationsCommand;
use App\Radio\Application\Command\SyncDueRadioCountriesCommand;
use App\Radio\Application\CommandHandler\SyncDueRadioCountriesHandler;
use App\Radio\Application\Port\RadioPublicIdentityInterface;
use App\Radio\Application\Port\StationSyncPortInterface;
use App\Radio\Domain\Model\CountrySubscription\CountrySubscription;
use App\Radio\Domain\Model\RadioSource\RadioSource;
use App\Radio\Domain\Repository\CountrySubscription\CountrySubscriptionRepositoryInterface;
use App\Radio\Domain\Repository\RadioSource\RadioSourceRepositoryInterface;
use App\Radio\Domain\Repository\RadioStation\RadioStationRepositoryInterface;
use App\Radio\Domain\ValueObject\SyncConfig;
use App\Radio\Infrastructure\CountrySubscriptionService;
use App\Radio\Infrastructure\RadioStationService;
use App\Shared\Application\Exception\ConflictException;
use App\Tests\Functional\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class CountrySubscriptionControllerTest extends TestCase
{
    private const string URI = '/api/radio/subscriptions';

    public function testSubscribingAnswersTheSubscriptionInTheDataEnvelope(): void
    {
        $user = $this->createTestUser();
        $sourceId = $this->source()->getPublicId()->toString();

        $body = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::URI, $user, ['sourceId' => $sourceId, 'countryCode' => 'DK']),
            201,
            'data',
        );

        self::assertSame(['data'], array_keys($body));
        self::assertSame(['publicId', 'userId', 'sourceId', 'countryCode', 'lastSyncedAt', 'createdAt'], array_keys($body['data']));
        self::assertSame($user->getPublicId()->toString(), $body['data']['userId']);
        self::assertSame($sourceId, $body['data']['sourceId']);
        self::assertSame('DK', $body['data']['countryCode']);
        self::assertNull($body['data']['lastSyncedAt']);
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $user), 200, 'data');
        self::assertSame([$body['data']], $list['data'], 'The list answers the subscription in the shape the subscribe answered.');
    }

    public function testSubscribingToASubscribedCountryAgainAnswersConflict(): void
    {
        $user = $this->createTestUser();
        $payload = ['sourceId' => $this->source()->getPublicId()->toString(), 'countryCode' => 'DK'];
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $user, $payload), 201);

        $error = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $user, $payload), 409, 'error');

        self::assertSame(409, $error['error']['code']);
        self::assertSame('Already subscribed to this country.', $error['error']['message']);
    }

    public function testTheLoserOfTwoConcurrentSubscriptionsGetsAConflict(): void
    {
        $container = static::getContainer();
        $user = $this->createTestUser();
        $source = $this->source();
        $container->get(CountrySubscriptionRepositoryInterface::class)->save(CountrySubscription::create($user->getId(), $source->getId(), 'DK'));
        $beforeTheOtherCommit = $this->createStub(CountrySubscriptionRepositoryInterface::class);
        $beforeTheOtherCommit->method('findByUserAndSourceAndCountry')->willReturn(null);
        $beforeTheOtherCommit->method('findBySourceAndCountry')->willReturn([]);
        $beforeTheOtherCommit->method('save')->willReturnCallback($container->get(CountrySubscriptionRepositoryInterface::class)->save(...));

        $this->expectException(ConflictException::class);

        new CountrySubscriptionService(
            $beforeTheOtherCommit,
            $container->get(RadioPublicIdentityInterface::class),
            $container->get(RadioSourceRepositoryInterface::class),
            $this->createStub(StationSyncPortInterface::class),
            $container->get(MessageBusInterface::class),
            new MockClock(),
        )->subscribe($user->getId(), $source->getId(), 'DK');
    }

    public function testTheFirstSubscriptionToACountryQueuesItsStationSync(): void
    {
        $source = $this->source();
        $payload = ['sourceId' => $source->getPublicId()->toString(), 'countryCode' => 'DK'];

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $this->createTestUser(), $payload), 201);

        self::assertEquals([new SyncCountryStationsCommand($source->getId(), 'DK')], $this->queuedSyncs());
    }

    public function testASyncDatesEverySubscriptionToTheCountryAndALaterSubscriberNeedsNone(): void
    {
        $source = $this->source();
        $subscriptions = static::getContainer()->get(CountrySubscriptionRepositoryInterface::class);
        $first = CountrySubscription::create($this->createTestUser()->getId(), $source->getId(), 'DK');
        $elsewhere = CountrySubscription::create($first->getUserId(), $source->getId(), 'SE');
        $subscriptions->save($first);
        $subscriptions->save($elsewhere);
        $directory = $this->createStub(StationSyncPortInterface::class);
        $directory->method('fetchStationsByCountry')->willReturn([['id' => 'one', 'name' => 'One', 'streams' => []]]);

        $synced = new RadioStationService(
            static::getContainer()->get(RadioStationRepositoryInterface::class),
            static::getContainer()->get(RadioSourceRepositoryInterface::class),
            $directory,
            $subscriptions,
        )->syncCountryStations($source->getId(), 'DK');

        self::assertSame(1, $synced);
        self::assertNotNull($subscriptions->find($first->getId())?->getLastSyncedAt());
        self::assertNull($subscriptions->find($elsewhere->getId())?->getLastSyncedAt());

        $later = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::URI, $this->createTestUser(), [
                'sourceId' => $source->getPublicId()->toString(), 'countryCode' => 'DK',
            ]),
            201,
            'data',
        );

        self::assertNotNull($later['data']['lastSyncedAt']);
        self::assertSame([], $this->queuedSyncs());
    }

    public function testTheScheduledRunQueuesEachDueCountryOnce(): void
    {
        $container = static::getContainer();
        $subscriptions = $container->get(CountrySubscriptionRepositoryInterface::class);
        $scheduled = $this->source('0 */6 * * *');
        $onRequest = $this->source();
        $retired = $this->source('0 */6 * * *');
        $retired->deactivate();
        $container->get(RadioSourceRepositoryInterface::class)->save($retired);
        $before = new \DateTimeImmutable('2026-12-24T11:59:00Z');
        $after = new \DateTimeImmutable('2026-12-24T12:01:00Z');
        [$one, $two] = [$this->createTestUser()->getId(), $this->createTestUser()->getId()];
        foreach ([
            [$one, $scheduled, 'DK', $before], [$two, $scheduled, 'DK', $before], [$one, $scheduled, 'SE', $after],
            [$one, $scheduled, 'NO', null], [$one, $onRequest, 'DK', null], [$one, $retired, 'FI', null],
        ] as [$user, $source, $country, $syncedAt]) {
            $subscription = CountrySubscription::create($user, $source->getId(), $country);
            if ($syncedAt !== null) {
                $subscription->markSynced($syncedAt);
            }
            $subscriptions->save($subscription);
        }
        $service = new CountrySubscriptionService(
            $subscriptions,
            $container->get(RadioPublicIdentityInterface::class),
            $container->get(RadioSourceRepositoryInterface::class),
            $this->createStub(StationSyncPortInterface::class),
            $container->get(MessageBusInterface::class),
            new MockClock('2026-12-24T13:07:00Z'),
        );

        $outcome = new SyncDueRadioCountriesHandler($service)(new SyncDueRadioCountriesCommand());

        self::assertSame('Queued the station sync of 2 countries.', $outcome);
        self::assertEquals([
            new SyncCountryStationsCommand($scheduled->getId(), 'DK'),
            new SyncCountryStationsCommand($scheduled->getId(), 'NO'),
        ], $this->queuedSyncs());
    }

    /** @return list<object> the station syncs queued since the last call */
    private function queuedSyncs(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent());
        $transport->reset();

        return array_values(array_filter($messages, static fn (object $message): bool => $message instanceof SyncCountryStationsCommand));
    }

    private function source(?string $schedule = null): RadioSource
    {
        $source = RadioSource::create('Provider', 'iprd', new SyncConfig('https://radio.baander.app', $schedule, []));
        static::getContainer()->get(RadioSourceRepositoryInterface::class)->save($source);

        return $source;
    }
}
