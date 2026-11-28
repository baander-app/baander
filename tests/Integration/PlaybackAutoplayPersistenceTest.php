<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Session\Domain\Model\Playback\PlaybackViewingContext;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\PlaybackViewingStore;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PlaybackAutoplayPersistenceTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    /** @return iterable<string,array{string}> */
    public static function titleKinds(): iterable
    {
        yield 'episode' => ['episode'];
        yield 'movie' => ['movie'];
        yield 'extra' => ['extra'];
    }

    #[DataProvider('titleKinds')]
    public function testGenerationAndCancellationSurviveColdReadsAndFenceDepartingReports(string $kind): void
    {
        $owner = $this->createUser();
        $video = new PublicId();
        $episode = new PublicId();
        $connection = $this->manager->getConnection();
        $store = new PlaybackStore($this->manager);
        $connection->beginTransaction();
        $session = $store->lockSession($owner->toString());
        $session->control('load', new PlaybackMedia('video', $video, new PlaybackViewingContext($kind, $episode)), null, null, 25.0, PlaybackState::Playing);
        $session->beginViewing();
        $session->cancelAutoplay();
        $generation = $session->viewing()['generation'];
        $store->saveSession($session);
        $connection->commit();
        $this->manager->clear();

        $authority = new PlaybackViewingStore($this->manager);
        self::assertTrue($authority->accepts($owner, $generation, $video, $kind, $episode));
        self::assertFalse($authority->accepts($owner, $generation, $video, $kind, new PublicId()));
        $connection->beginTransaction();
        $restored = $store->lockSession($owner->toString());
        self::assertSame(['generation' => $generation, 'cancelled' => true, 'previousGeneration' => null], $restored->viewing());
        $restored->beginViewing(advanced: true);
        $store->saveSession($restored);
        $connection->commit();
        self::assertFalse($authority->accepts($owner, $generation, $video, $kind, $episode));
        self::assertTrue($authority->accepts($owner, $restored->viewing()['generation'], $video, $kind, $episode));
        $stored = $this->observer->fetchAssociative('SELECT viewing_generation, previous_viewing_generation, autoplay_cancelled FROM listening_sessions WHERE user_id = ?', [$owner->toString()]);
        self::assertSame($restored->viewing()['generation'], $stored['viewing_generation']);
        self::assertSame($generation, $stored['previous_viewing_generation']);
        self::assertFalse($stored['autoplay_cancelled']);
    }
}
