<?php

declare(strict_types=1);

namespace App\Tests\Functional\Radio;

use App\Radio\Application\Port\RadioPublicIdentityInterface;
use App\Radio\Application\Port\StationSyncPortInterface;
use App\Radio\Domain\Model\CountrySubscription\CountrySubscription;
use App\Radio\Domain\Model\RadioSource\RadioSource;
use App\Radio\Domain\Repository\CountrySubscription\CountrySubscriptionRepositoryInterface;
use App\Radio\Domain\Repository\RadioSource\RadioSourceRepositoryInterface;
use App\Radio\Domain\ValueObject\SyncConfig;
use App\Radio\Infrastructure\CountrySubscriptionService;
use App\Shared\Application\Exception\ConflictException;
use App\Tests\Functional\TestCase;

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
        $beforeTheOtherCommit->method('save')->willReturnCallback($container->get(CountrySubscriptionRepositoryInterface::class)->save(...));

        $this->expectException(ConflictException::class);

        new CountrySubscriptionService(
            $beforeTheOtherCommit,
            $container->get(RadioPublicIdentityInterface::class),
            $container->get(RadioSourceRepositoryInterface::class),
            $this->createStub(StationSyncPortInterface::class),
        )->subscribe($user->getId(), $source->getId(), 'DK');
    }

    private function source(): RadioSource
    {
        $source = RadioSource::create('Provider', 'iprd', new SyncConfig('https://radio.baander.app', null, []));
        static::getContainer()->get(RadioSourceRepositoryInterface::class)->save($source);

        return $source;
    }
}
