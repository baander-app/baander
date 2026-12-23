<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Session\Application\Port\PlaybackOperation;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A TV registers as a playback destination of its own kind, is released as a browser tab is, and can refuse a send. */
final class PlaybackTvDestinationTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    private const array TV = ['kind' => 'tv', 'name' => 'Living room TV'];

    public function testATvRegistersAndIsListedAmongTheDestinationsWithItsNameAndKind(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $browser = $this->endpoint($service, $owner);

        $registered = $service->execute($owner, PlaybackOperation::Endpoint, $this->tabOnAPage($owner, self::TV));

        $listed = array_column($registered['destinations'], null, 'incarnationId');
        $tv = $listed[$registered['endpoint']['incarnationId']];
        self::assertSame(['name' => 'Living room TV', 'kind' => 'tv', 'available' => true], ['name' => $tv['name'], 'kind' => $tv['kind'], 'available' => $tv['available']]);
        self::assertSame('browser', $listed[$browser['incarnationId']]['kind']);
        self::assertSame('tv', $this->observer->fetchOne('SELECT kind FROM playback_destinations WHERE public_id=?', [$registered['endpoint']['destinationId']]));

        // The socket hands a registration to the coordinator without the HTTP request's validation.
        $destinations = (int) $this->observer->fetchOne('SELECT count(*) FROM playback_destinations WHERE user_id=?', [$owner->toString()]);
        try {
            $service->execute($owner, PlaybackOperation::Endpoint, $this->tabOnAPage($owner, ['kind' => 'speaker']));
            self::fail('A registration of an unsupported kind was accepted.');
        } catch (InvalidInputException $error) {
            self::assertSame('Unsupported playback destination kind.', $error->getMessage());
        }
        self::assertSame($destinations, (int) $this->observer->fetchOne('SELECT count(*) FROM playback_destinations WHERE user_id=?', [$owner->toString()]));
    }

    /** @return iterable<string,array{string}> */
    public static function refusals(): iterable
    {
        yield 'declined at the TV' => ['declined_at_destination'];
        yield 'the TV is busy' => ['destination_busy'];
    }

    #[DataProvider('refusals')]
    public function testASendThatTheTvRefusesFailsAndTheSenderKeepsItsRunnerAndIsToldWhy(string $reason): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner);
        $playing = $this->playing($service, $owner, $phone);
        $tv = $this->endpoint($service, $owner, self::TV);
        $send = ['requestId' => new Uuid()->toString(), 'expectedRevision' => $playing['revision'], 'targetIncarnationId' => $tv['incarnationId']];
        $service->execute($owner, PlaybackOperation::Transfer, $send);
        $prepare = $this->pending($service, $owner, $tv)['commands'][0];
        self::assertSame('prepare', $prepare['type']);

        $refused = $this->ack($service, $owner, $tv, $prepare, 'rejected', rejectionReason: $reason);

        self::assertNull($refused['transfer']);
        self::assertSame($phone['incarnationId'], $refused['activeIncarnationId']);
        self::assertSame('playing', $refused['desiredState']);
        self::assertSame('playing', $refused['observedState']);
        self::assertSame(42.5, $refused['position']);
        // The phone was never asked to quiesce, so nothing is owed to it.
        self::assertSame([], $this->unanswered($owner));
        self::assertSame($reason, $this->observer->fetchOne('SELECT rejection_reason FROM playback_commands WHERE id=?', [$prepare['id']]));
        // The sender reads its send again under the same request identity and learns why it failed.
        $read = $service->execute($owner, PlaybackOperation::Transfer, $send);
        self::assertSame(['state' => 'failed', 'rejectionReason' => $reason], array_intersect_key($read['transferResult'], ['state' => true, 'rejectionReason' => true]));
        self::assertSame($phone['incarnationId'], $read['activeIncarnationId']);
    }

    public function testAPausedTvThatHasGoneIsReleasedAsABrowserIs(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $tv = $this->endpoint($service, $owner, self::TV);
        $paused = $this->paused($service, $owner, $tv);
        $phone = $this->endpoint($service, $owner);
        self::assertSame($tv['incarnationId'], $this->pending($service, $owner, $phone)['activeIncarnationId']);

        $this->expireRegistration($tv['incarnationId']);
        $released = $this->pending($service, $owner, $phone);

        self::assertNull($released['activeIncarnationId']);
        self::assertSame('paused', $released['desiredState']);
        self::assertSame('paused', $released['observedState']);
        self::assertSame(43.0, $released['position']);
        self::assertSame($paused['revision'] + 1, $released['revision']);
        self::assertTrue($this->incarnation($tv['incarnationId'])['retired']);
    }

    public function testAStoppedTvThatHasGoneIsReleasedAsABrowserIs(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $tv = $this->endpoint($service, $owner, self::TV);
        $stopped = $this->stopped($service, $owner, $tv);
        $phone = $this->endpoint($service, $owner);
        self::assertSame($tv['incarnationId'], $this->pending($service, $owner, $phone)['activeIncarnationId']);

        $this->expireRegistration($tv['incarnationId']);
        $released = $this->pending($service, $owner, $phone);

        self::assertNull($released['activeIncarnationId']);
        self::assertSame('stopped', $released['desiredState']);
        self::assertSame('stopped', $released['observedState']);
        self::assertSame(42.5, $released['position']);
        self::assertSame($stopped['revision'] + 1, $released['revision']);
        self::assertTrue($this->incarnation($tv['incarnationId'])['retired']);
    }

    public function testAPhoneTakesOverFromATvThatVanishedWithoutAReportOnceItsRegistrationLapses(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $tv = $this->endpoint($service, $owner, self::TV);
        $playing = $this->playing($service, $owner, $tv);
        $phone = $this->endpoint($service, $owner);
        $override = fn(): array => $service->execute($owner, PlaybackOperation::Override, ['requestId' => new Uuid()->toString(),
            'expectedRevision' => $playing['revision'], 'incarnationId' => $phone['incarnationId']], $phone['capability']);

        // While the TV still reports, the server can reach it and cannot tell a crashed box from a playing one.
        $this->assertRefused('The destination is still connected. Stop playback there.', $service, $owner, PlaybackOperation::Override,
            ['requestId' => new Uuid()->toString(), 'expectedRevision' => $playing['revision'], 'incarnationId' => $phone['incarnationId']], $phone);

        $this->expireRegistration($tv['incarnationId']);
        $overridden = $override();

        self::assertNull($overridden['activeIncarnationId']);
        self::assertSame('paused', $overridden['desiredState']);
        self::assertSame('paused', $overridden['observedState']);
        self::assertSame(42.5, $overridden['position']);
        self::assertSame('overridden', $overridden['requestResult']['outcome']);
        self::assertSame(['observed_state' => 'playing', 'retired' => true], array_intersect_key($this->incarnation($tv['incarnationId']), ['observed_state' => true, 'retired' => true]));
        $transfer = $service->execute($owner, PlaybackOperation::Transfer, ['requestId' => new Uuid()->toString(), 'expectedRevision' => $overridden['revision'],
            'targetIncarnationId' => $phone['incarnationId']]);
        self::assertNull($transfer['transfer']['sourceIncarnationId']);
        self::assertSame(42.5, $transfer['position']);
    }

    public function testATvThatReportsItsCloseReleasesTheSessionAtOnce(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $tv = $this->endpoint($service, $owner, self::TV);
        $playing = $this->playing($service, $owner, $tv);

        $closed = $service->execute($owner, PlaybackOperation::Close, ['incarnationId' => $tv['incarnationId'], 'checkpoint' => [
            'revision' => $playing['revision'], 'media' => $playing['media'], 'currentTrackIndex' => $playing['currentTrackIndex'], 'position' => 97.25,
        ]], $tv['capability']);

        self::assertNull($closed['activeIncarnationId']);
        self::assertSame('paused', $closed['observedState']);
        self::assertSame(97.25, $closed['position']);
        // The TV is unavailable at once: nobody waits for its registration to lapse.
        self::assertFalse(array_column($closed['destinations'], 'available', 'incarnationId')[$tv['incarnationId']]);
        self::assertSame(['observed_state' => 'stopped', 'position' => 97.25, 'retired' => true, 'available' => false], $this->incarnation($tv['incarnationId']));
    }
}
