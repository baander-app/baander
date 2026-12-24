<?php

declare(strict_types=1);

namespace App\Tests\Functional\Radio;

use App\Radio\Application\Port\RadioPublicIdentityInterface;
use App\Radio\Domain\Model\RadioSource\RadioSource;
use App\Radio\Domain\Model\RadioStation\RadioStation;
use App\Radio\Domain\Model\StarredStation\StarredStation;
use App\Radio\Domain\Repository\RadioSource\RadioSourceRepositoryInterface;
use App\Radio\Domain\Repository\RadioStation\RadioStationRepositoryInterface;
use App\Radio\Domain\Repository\StarredStation\StarredStationRepositoryInterface;
use App\Radio\Domain\ValueObject\SyncConfig;
use App\Radio\Infrastructure\StarredStationService;
use App\Shared\Application\Exception\ConflictException;
use App\Tests\Functional\TestCase;

final class StarredStationControllerTest extends TestCase
{
    private const string URI = '/api/radio/starred';

    public function testStarringAStationAnswersTheStarredStationInTheDataEnvelope(): void
    {
        $user = $this->createTestUser();
        $station = $this->station();

        $body = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::URI, $user, ['stationId' => $station->getPublicId()->toString()]),
            201,
            'data',
        );

        self::assertSame(['data'], array_keys($body));
        self::assertSame(['userId', 'stationId', 'starredAt'], array_keys($body['data']));
        self::assertSame($user->getPublicId()->toString(), $body['data']['userId']);
        self::assertSame($station->getPublicId()->toString(), $body['data']['stationId']);
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $user), 200, 'data');
        self::assertSame([$body['data']], $list['data'], 'The list answers the starred station in the shape the star answered.');
    }

    public function testStarringAStarredStationAgainAnswersConflict(): void
    {
        $user = $this->createTestUser();
        $stationId = $this->station()->getPublicId()->toString();
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $user, ['stationId' => $stationId]), 201);

        $error = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $user, ['stationId' => $stationId]), 409, 'error');

        self::assertSame(409, $error['error']['code']);
        self::assertSame('Station already starred.', $error['error']['message']);
    }

    public function testTakingAStarAwayTwiceAnswersNoContentBothTimes(): void
    {
        $user = $this->createTestUser();
        $stationId = $this->station()->getPublicId()->toString();
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $user, ['stationId' => $stationId]), 201);

        $answers = array_map(fn (): int => $this->authenticatedRequest('DELETE', self::URI . '/' . $stationId, $user)->getStatusCode(), range(1, 2));

        self::assertSame([204, 204], $answers);

        self::assertSame([], $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $user), 200, 'data')['data']);
    }

    public function testTheLoserOfTwoConcurrentStarsGetsAConflict(): void
    {
        $container = static::getContainer();
        $user = $this->createTestUser();
        $station = $this->station();
        $container->get(StarredStationRepositoryInterface::class)->save(StarredStation::create($user->getId(), $station->getId()));
        $beforeTheOtherCommit = $this->createStub(StarredStationRepositoryInterface::class);
        $beforeTheOtherCommit->method('findByUserIdAndStationId')->willReturn(null);
        $beforeTheOtherCommit->method('save')->willReturnCallback($container->get(StarredStationRepositoryInterface::class)->save(...));

        $this->expectException(ConflictException::class);

        new StarredStationService(
            $beforeTheOtherCommit,
            $container->get(RadioPublicIdentityInterface::class),
            $container->get(RadioStationRepositoryInterface::class),
        )->star($user->getId(), $station->getId());
    }

    private function station(): RadioStation
    {
        $container = static::getContainer();
        $source = RadioSource::create('Provider', 'iprd', new SyncConfig('https://radio.baander.app', null, []));
        $container->get(RadioSourceRepositoryInterface::class)->save($source);
        $station = RadioStation::create($source->getId(), bin2hex(random_bytes(8)), 'Station', 'DK', []);
        $container->get(RadioStationRepositoryInterface::class)->save($station);

        return $station;
    }
}
