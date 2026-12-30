<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A runner that was asked something and gives no sign of life is soon shown as unavailable, and is never replaced by itself. */
final class PlaybackSilentRunnerTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    /** @param array<string,mixed> $payload */
    #[DataProvider('controls')]
    public function testARegistrationHoldsThreeSecondsOnceItsRunnerWasAsked(string $action, array $payload): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner, ['capabilities' => ['song', 'video', 'volume']]);
        $playing = $this->playing($service, $owner, $runner);
        $asker = $this->endpoint($service, $owner);
        self::assertGreaterThan(25, $this->secondsLeft($runner));

        $asked = $this->controlFrom($service, $owner, $asker, $playing['revision'], $action, $payload);

        self::assertNull($asked['requestResult']['outcome']);
        self::assertTrue($this->isAvailable($asked, $runner));
        self::assertEqualsWithDelta(3, $this->secondsLeft($runner), 1);
        self::assertGreaterThan(25, $this->secondsLeft($asker));
    }

    /** @return iterable<string,array{string,array<string,mixed>}> */
    public static function controls(): iterable
    {
        yield 'pause' => ['pause', []];
        yield 'seek' => ['seek', ['position' => 90.0]];
        yield 'volume' => ['volume', ['volume' => 0.5]];
        yield 'stop' => ['stop', []];
    }

    public function testAnExternalReceiverKeepsItsTime(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner, ['kind' => 'cast']);
        $playing = $this->playing($service, $owner, $runner);

        $this->controlFrom($service, $owner, $this->endpoint($service, $owner), $playing['revision'], 'pause');

        self::assertGreaterThan(25, $this->secondsLeft($runner));
    }

    public function testTheAnswerAndAReportEachRenewTheRegistration(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner, ['capabilities' => ['song', 'video', 'volume']]);
        $playing = $this->playing($service, $owner, $runner);
        $asker = $this->endpoint($service, $owner);

        $asked = $this->controlFrom($service, $owner, $asker, $playing['revision'], 'seek', ['position' => 90.0]);
        // The runner needs longer, as for a title that loads over a slow connection.
        $service->execute($owner, PlaybackOperation::Observe, ['incarnationId' => $runner['incarnationId'], 'expectedRevision' => $asked['revision'],
            'observedState' => 'playing', 'position' => 43.0], $runner['capability']);
        self::assertGreaterThan(25, $this->secondsLeft($runner));

        $this->expireRegistration($runner['incarnationId']);
        $answered = $this->answer($service, $owner, $runner, 'applied', 90.0);
        self::assertGreaterThan(25, $this->secondsLeft($runner));

        // A refusal is an answer too.
        $this->controlFrom($service, $owner, $asker, $answered['revision'], 'volume', ['volume' => 0.5]);
        $this->answer($service, $owner, $runner, 'rejected');
        self::assertGreaterThan(25, $this->secondsLeft($runner));
    }

    public function testTheListenerMayEndTheHoldWhileTheControlStillWaits(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner);
        $playing = $this->playing($service, $owner, $runner);
        $asker = $this->endpoint($service, $owner);
        $asked = $this->controlFrom($service, $owner, $asker, $playing['revision'], 'seek', ['position' => 90.0]);
        $this->assertRefused('The destination is still connected. Stop playback there.', $service, $owner, PlaybackOperation::Override, self::override($asker, $asked['revision']), $asker);
        $this->expireRegistration($runner['incarnationId']);

        // Nobody takes over by itself, and the session keeps what the listener asked for.
        $seen = $service->execute($owner, PlaybackOperation::Snapshot, []);
        self::assertFalse($this->isAvailable($seen, $runner));
        self::assertSame([$runner['incarnationId'], $asked['revision']], [$seen['activeIncarnationId'], $seen['revision']]);
        $this->assertRefused('The device that has playback has not answered the last request yet. Try again in a moment.', $service, $owner,
            PlaybackOperation::Control, ['requestId' => new Uuid()->toString(), 'expectedRevision' => $seen['revision'], 'action' => 'play']);

        $overridden = $service->execute($owner, PlaybackOperation::Override, self::override($asker, $seen['revision']), $asker['capability']);

        self::assertNull($overridden['activeIncarnationId']);
        self::assertSame(['paused', 90.0], [$overridden['desiredState'], $overridden['position']]);
        self::assertSame([], $this->unanswered($owner));
        self::assertSame('playing', $this->playing($service, $owner, $asker)['observedState']);
    }

    public function testARunnerThatWasOnlySlowGoesOn(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner);
        $playing = $this->playing($service, $owner, $runner);
        $asker = $this->endpoint($service, $owner);
        $this->controlFrom($service, $owner, $asker, $playing['revision'], 'pause');
        $this->expireRegistration($runner['incarnationId']);
        self::assertFalse($this->isAvailable($service->execute($owner, PlaybackOperation::Snapshot, []), $runner));

        $answered = $this->answer($service, $owner, $runner, 'paused', 44.0);

        self::assertTrue($this->isAvailable($answered, $runner));
        self::assertSame([$runner['incarnationId'], 'paused'], [$answered['activeIncarnationId'], $answered['observedState']]);
        $this->controlFrom($service, $owner, $asker, $answered['revision'], 'play');
        self::assertSame('playing', $this->answer($service, $owner, $runner, 'playing', 44.0)['observedState']);
    }

    public function testATransferFromARunnerThatGivesNoSignOfLifeFailsAndLeavesItTheSession(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        ['source' => $source, 'target' => $target, 'request' => $request] = $this->transferBetweenPages($service, $owner, true, 'quiescing');
        // A lapse ends the transfer here, so the source has longer than for a control.
        self::assertEqualsWithDelta(6, $this->secondsLeft($source), 1);
        self::assertGreaterThan(25, $this->secondsLeft($target));
        self::assertSame('quiesce', $this->pending($service, $owner, $source)['commands'][0]['type']);
        $this->expireRegistration($source['incarnationId']);

        $failed = $service->execute($owner, PlaybackOperation::Transfer, $request);

        self::assertSame('failed', $failed['transferResult']['state']);
        self::assertNull($failed['transfer']);
        self::assertSame([$source['incarnationId'], 'unknown'], [$failed['activeIncarnationId'], $failed['observedState']]);
        self::assertFalse($this->isAvailable($failed, $source));
        self::assertSame([], $this->unanswered($owner));

        // It was only slow, and plays on: its next report shows that, and nobody else has begun.
        $service->execute($owner, PlaybackOperation::Observe, ['incarnationId' => $source['incarnationId'], 'expectedRevision' => $failed['revision'],
            'observedState' => 'playing', 'position' => 55.0], $source['capability']);
        $back = $service->execute($owner, PlaybackOperation::Snapshot, []);
        self::assertSame([$source['incarnationId'], 'playing'], [$back['activeIncarnationId'], $back['observedState']]);
        self::assertTrue($this->isAvailable($back, $source));
    }

    /** @param list<string> $before What the source does between the lapse of its registration and its answer. */
    #[TestWith([[]])]
    #[TestWith([['snapshot']])]
    #[TestWith([['observation']])]
    public function testASourceThatQuiescesLateHandsPlaybackOver(array $before): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        ['source' => $source, 'target' => $target] = $this->transferBetweenPages($service, $owner, true, 'quiescing');
        $quiesce = $this->pending($service, $owner, $source)['commands'][0];
        $this->expireRegistration($source['incarnationId']);
        foreach ($before as $report) {
            $snapshot = $report === 'snapshot' ? $this->pending($service, $owner, $source)
                : $service->execute($owner, PlaybackOperation::Observe, ['incarnationId' => $source['incarnationId'], 'expectedRevision' => $quiesce['revision'],
                    'observedState' => 'playing', 'position' => 49.0], $source['capability']);
            self::assertSame('quiescing', $snapshot['transfer']['state']);
        }

        $quiesced = $this->ack($service, $owner, $source, $quiesce, 'quiesced', 50.0);

        self::assertSame('starting', $quiesced['transfer']['state']);
        self::assertTrue($this->isAvailable($quiesced, $source));
        $started = $this->answer($service, $owner, $target, 'started');
        self::assertSame([$target['incarnationId'], 'playing', 50.0], [$started['activeIncarnationId'], $started['desiredState'], $started['position']]);
    }

    public function testAQuiescedAnswerAfterTheTransferEndedStartsNothing(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        ['source' => $source, 'target' => $target] = $this->transferBetweenPages($service, $owner, true, 'quiescing');
        $quiesce = $this->pending($service, $owner, $source)['commands'][0];
        $this->expireRegistration($source['incarnationId']);
        self::assertNull($this->pending($service, $owner, $target)['transfer']);

        try {
            $this->ack($service, $owner, $source, $quiesce, 'quiesced', 50.0);
            self::fail('An answer to a transfer that has ended was accepted.');
        } catch (ConflictException $error) {
            self::assertSame('Command outcome has already been recorded.', $error->getMessage());
        }

        $snapshot = $this->pending($service, $owner, $target);
        self::assertSame([], $snapshot['commands']);
        self::assertSame($source['incarnationId'], $snapshot['activeIncarnationId']);
    }

    public function testATargetThatPreparedLateIsStarted(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        ['target' => $target] = $this->transferBetweenPages($service, $owner, false, 'preparing');
        $prepare = $this->pending($service, $owner, $target)['commands'][0];
        $this->expireRegistration($target['incarnationId']);

        $prepared = $this->ack($service, $owner, $target, $prepare, 'prepared');

        self::assertSame('starting', $prepared['transfer']['state']);
        self::assertTrue($this->isAvailable($prepared, $target));
    }

    public function testASourceThatAnsweredKeepsItsRegistrationAndATargetItsTime(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        ['source' => $source, 'target' => $target] = $this->transferBetweenPages($service, $owner, true, 'starting');

        self::assertGreaterThan(25, $this->secondsLeft($source));
        self::assertGreaterThan(25, $this->secondsLeft($target));
    }

    public function testAQuestionNeverRenewsARegistrationThatHasEnded(): void
    {
        $owner = $this->createUser();
        $service = $this->coordinator();
        $runner = $this->endpoint($service, $owner);
        $playing = $this->playing($service, $owner, $runner);
        $this->expireRegistration($runner['incarnationId']);

        $service->execute($owner, PlaybackOperation::Control, ['requestId' => new Uuid()->toString(), 'expectedRevision' => $playing['revision'], 'action' => 'stop']);

        self::assertLessThan(0, $this->secondsLeft($runner));
    }

    /**
     * @param array<string,mixed> $asker
     * @return array<string,mixed>
     */
    private static function override(array $asker, int $revision): array
    {
        return ['requestId' => new Uuid()->toString(), 'expectedRevision' => $revision, 'incarnationId' => $asker['incarnationId']];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<string,mixed> $endpoint
     */
    private function isAvailable(array $snapshot, array $endpoint): bool
    {
        return array_column($snapshot['destinations'], 'available', 'incarnationId')[$endpoint['incarnationId']];
    }

    /** @param array<string,mixed> $endpoint */
    private function secondsLeft(array $endpoint): float
    {
        return (float) $this->observer->fetchOne('SELECT extract(epoch FROM expires_at-clock_timestamp()) FROM playback_destination_incarnations WHERE id=?', [$endpoint['incarnationId']]);
    }
}
