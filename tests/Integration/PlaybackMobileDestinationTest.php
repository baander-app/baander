<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Session\Application\Port\PlaybackOperation;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A phone or tablet registers as a playback destination of its own kind and is released and overridden as a browser tab is. */
final class PlaybackMobileDestinationTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    private const array PHONE = ['kind' => 'mobile', 'name' => 'Pocket phone'];

    public function testAPhoneRegistersIsListedWithItsNameAndKindAndTakesASend(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $browser = $this->endpoint($service, $owner);
        $playing = $this->playing($service, $owner, $browser);

        $registered = $service->execute($owner, PlaybackOperation::Endpoint, $this->tabOnAPage($owner, self::PHONE));
        $phone = $registered['endpoint'];

        $listed = array_column($registered['destinations'], null, 'incarnationId')[$phone['incarnationId']];
        self::assertSame(['name' => 'Pocket phone', 'kind' => 'mobile', 'available' => true], ['name' => $listed['name'], 'kind' => $listed['kind'], 'available' => $listed['available']]);
        self::assertSame('mobile', $this->observer->fetchOne('SELECT kind FROM playback_destinations WHERE public_id=?', [$phone['destinationId']]));

        $service->execute($owner, PlaybackOperation::Transfer, ['requestId' => new Uuid()->toString(), 'expectedRevision' => $playing['revision'],
            'targetIncarnationId' => $phone['incarnationId']]);
        $this->answer($service, $owner, $phone, 'prepared');
        $this->answer($service, $owner, $browser, 'quiesced', 50.0);
        $started = $this->answer($service, $owner, $phone, 'started');

        self::assertNull($started['transfer']);
        self::assertSame($phone['incarnationId'], $started['activeIncarnationId']);
        self::assertSame(50.0, $started['position']);
    }

    /** @return iterable<string,array{string,float}> */
    public static function confirmedRests(): iterable
    {
        yield 'paused' => ['paused', 43.0];
        yield 'stopped' => ['stopped', 42.5];
    }

    #[DataProvider('confirmedRests')]
    public function testAConfirmedPhoneThatHasGoneIsReleasedAsABrowserIs(string $rest, float $position): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $rested = $rest === 'paused' ? $this->paused($service, $owner, $phone) : $this->stopped($service, $owner, $phone);
        $browser = $this->endpoint($service, $owner);
        self::assertSame($phone['incarnationId'], $this->pending($service, $owner, $browser)['activeIncarnationId']);

        $this->expireRegistration($phone['incarnationId']);
        $released = $this->pending($service, $owner, $browser);

        self::assertNull($released['activeIncarnationId']);
        self::assertSame($rest, $released['desiredState']);
        self::assertSame($rest, $released['observedState']);
        self::assertSame($position, $released['position']);
        self::assertSame($rested['revision'] + 1, $released['revision']);
        self::assertTrue($this->incarnation($phone['incarnationId'])['retired']);
    }

    public function testAnotherDeviceOverridesAPlayingPhoneThatVanished(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $playing = $this->playing($service, $owner, $phone);
        $browser = $this->endpoint($service, $owner);
        $this->expireRegistration($phone['incarnationId']);

        $overridden = $service->execute($owner, PlaybackOperation::Override, ['requestId' => new Uuid()->toString(),
            'expectedRevision' => $playing['revision'], 'incarnationId' => $browser['incarnationId']], $browser['capability']);

        self::assertNull($overridden['activeIncarnationId']);
        self::assertSame('paused', $overridden['observedState']);
        self::assertSame(42.5, $overridden['position']);
        self::assertSame('overridden', $overridden['requestResult']['outcome']);
        self::assertTrue($this->incarnation($phone['incarnationId'])['retired']);
    }
}
