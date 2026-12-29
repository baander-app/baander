<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Domain\Playback;

use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackRate;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PlaybackRateTest extends TestCase
{
    #[TestWith([0.5, 0.5])]
    #[TestWith([1, 1.0])]
    #[TestWith([1.05, 1.05])]
    #[TestWith([3, 3.0])]
    // What a player with single precision reports for 1.15 and 2.95.
    #[TestWith([1.149999976158142, 1.15])]
    #[TestWith([2.950000047683716, 2.95])]
    public function testARateIsOneOfTheSteps(int|float $given, float $rate): void
    {
        self::assertSame($rate, PlaybackRate::fromInput($given));
    }

    #[TestWith([0.45])]
    #[TestWith([3.05])]
    #[TestWith([1.02])]
    #[TestWith([-1])]
    #[TestWith([NAN])]
    #[TestWith([INF])]
    #[TestWith(['1.5'])]
    #[TestWith([null])]
    public function testAnythingElseIsNoRate(mixed $given): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The rate must be 0.5 to 3 in steps of 0.05.'));

        PlaybackRate::fromInput($given);
    }

    public function testABookIsLoadedAtItsRateAndKeepsItUntilOtherMediaComes(): void
    {
        $book = new PlaybackMedia('spoken', new PublicId());
        $song = new PublicId();
        $session = ListeningSession::create(new Uuid(), [$song->toString()], 0, 0);

        $session->control('load', $book, null, null, 3600.0, PlaybackState::Playing, rate: 1.5);
        self::assertSame(1.5, $session->rate());
        self::assertSame([$song->toString()], $session->getQueue());

        $session->control('load', $book, null, null, 7200.0, PlaybackState::Playing);
        self::assertSame(1.5, $session->rate());

        $session->control('load', new PlaybackMedia('spoken', new PublicId()), null, null, null, PlaybackState::Playing);
        self::assertSame(1.0, $session->rate());

        $session->control('load', $book, null, null, null, PlaybackState::Playing, rate: 2.0);
        $session->control('load', new PlaybackMedia('song', $song), null, null, null, PlaybackState::Playing);
        self::assertSame(1.0, $session->rate());
    }

    #[TestWith(['song'])]
    #[TestWith(['video'])]
    public function testOnlyASpokenItemHasARate(string $kind): void
    {
        $session = ListeningSession::create(new Uuid(), [], 0, 0);
        $media = new PlaybackMedia($kind, new PublicId());
        $session->control('load', $media, null, null, null, PlaybackState::Playing);
        $revision = $session->revision();

        foreach (['rate' => null, 'load' => $media] as $action => $given) {
            try {
                $session->control($action, $given, null, null, null, null, rate: 1.5);
                self::fail('A rate for a ' . $kind . ' must be refused.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Only a book or an episode has a rate.', $error->getMessage());
            }
        }

        self::assertSame($revision, $session->revision());
        self::assertSame(1.0, $session->rate());
    }

    public function testARateControlChangesNothingElseAndNotTheRateBeforeItsAnswer(): void
    {
        $session = ListeningSession::create(new Uuid(), [], 0, 0);
        $book = new PlaybackMedia('spoken', new PublicId());
        $session->control('load', $book, null, null, 60.0, PlaybackState::Playing);
        $revision = $session->revision();

        $session->control('rate', null, null, null, null, null, rate: 1.25);

        self::assertSame($revision + 1, $session->revision());
        self::assertSame(1.0, $session->rate());
        self::assertSame([$book, 60.0, PlaybackState::Playing], [$session->media(), $session->getPosition(), $session->desiredState()]);

        $session->changeRate(1.25);
        self::assertSame(1.25, $session->rate());

        $this->expectExceptionObject(new InvalidArgumentException('Rate commands cannot change media, queue, position, volume or playback state.'));
        $session->control('rate', null, null, null, 90.0, null, rate: 1.5);
    }

    public function testAnObservationWithoutARateLeavesItAndOneOfASongIsIgnored(): void
    {
        $session = ListeningSession::create(new Uuid(), [], 0, 0);
        $session->control('load', new PlaybackMedia('spoken', new PublicId()), null, null, null, PlaybackState::Playing);

        $session->observePlayback(ObservedPlaybackState::Playing, 30.0, 1.75);
        $session->observePlayback(ObservedPlaybackState::Playing, 47.5);
        self::assertSame(1.75, $session->rate());

        $session->control('load', new PlaybackMedia('song', new PublicId()), null, null, null, PlaybackState::Playing);
        $session->observePlayback(ObservedPlaybackState::Playing, 10.0, 1.75);
        self::assertSame(1.0, $session->rate());
    }
}
