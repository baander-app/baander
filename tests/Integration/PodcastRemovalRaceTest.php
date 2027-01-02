<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use PHPUnit\Framework\TestCase;

/** The removal of a podcast in a process of its own, beside one that files an episode, and one that is killed. */
final class PodcastRemovalRaceTest extends TestCase
{
    use RacesTitleDeletion;

    private const string FEED = 'https://media.baander.app/havnesnak.xml';

    /** The arrival of a file holds the show, then the enclosure, and comes to the episode last. */
    public function testAPartWaitsForTheArrivalOfAFileBeforeItHoldsAnEpisode(): void
    {
        ['show' => $show, 'episodes' => [$episode]] = $this->podcast(1, subscribed: false);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM podcast_shows WHERE id = ? FOR NO KEY UPDATE', [$show['id']])->free();
        $this->gate->executeStatement('UPDATE podcast_enclosures SET attempts = attempts + 1 WHERE episode_id = ?', [$episode]);

        $removal = $this->start(new ReadDueFeedsCommand());
        $this->assertWaitsAt('podcast_shows', $removal);
        $this->gate->executeStatement('UPDATE podcast_episodes SET updated_at = now() WHERE id = ?', [$episode]);
        $this->gate->commit();

        $this->assertAllComplete($removal);
        self::assertSame(0, $this->observer()->fetchOne('SELECT count(*) FROM podcast_shows WHERE id = ?', [$show['id']]));
    }

    /** The first part takes ten episodes. Nothing leads to their pictures any more once they are gone. */
    public function testAKilledRemovalLeavesNoPictureThatNobodyShows(): void
    {
        ['show' => $show, 'library' => $library] = $this->podcast(12, subscribed: true);
        $gate = (string) random_int(1, PHP_INT_MAX);
        $this->gate->executeQuery('SELECT pg_advisory_lock(CAST(? AS bigint))', [$gate])->free();
        $removal = $this->start(new EndPodcastSubscriptionCommand(Uuid::fromString($this->leaving['id']), LibraryReadScope::unrestricted(), PublicId::fromString($show['public_id']), isAdministrator: true), $gate);
        // It stops before the commit of the feed, of the first ten episodes, and of the other two.
        for ($stop = 1; $stop <= 3; ++$stop) {
            self::assertNotNull(BlockedLockWait::waitOrExit($this->observer(), $removal, static fn (array $wait): bool => $wait['locktype'] === 'advisory', 'the gate'), $this->outputOf($removal));
            if ($stop < 3) {
                $this->gate->executeQuery('SELECT pg_advisory_unlock(CAST(? AS bigint))', [$gate])->free();
                $this->gate->executeQuery('SELECT pg_advisory_lock(CAST(? AS bigint))', [$gate])->free();
            }
        }
        proc_terminate($removal['process'], 9);
        $this->gate->executeQuery('SELECT pg_advisory_unlock(CAST(? AS bigint))', [$gate])->free();
        while ($this->observer()->fetchOne('SELECT 1 FROM pg_stat_activity WHERE application_name = ?', [$removal['application']]) !== false) {
            usleep(5000);
        }
        $pictures = fn (): int => $this->observer()->fetchOne('SELECT count(*) FROM images WHERE library_id = ?', [$library['id']]);
        self::assertSame([2, 2], [$this->observer()->fetchOne('SELECT count(*) FROM podcast_episodes WHERE show_id = ?', [$show['id']]), $pictures()]);

        $this->bus()->dispatch(new ReadDueFeedsCommand());

        self::assertSame(0, $pictures());
        self::assertSame(0, $this->observer()->fetchOne('SELECT count(*) FROM podcast_shows WHERE id = ?', [$show['id']]));
    }

    /** Two removals can find the same pictures unused, so each takes them in the order of their IDs. */
    public function testPicturesAreLockedInTheOrderOfTheirIds(): void
    {
        ['library' => $library] = $this->podcast(3, subscribed: false);
        $pictures = $this->observer()->fetchFirstColumn('SELECT id FROM images WHERE library_id = ? ORDER BY id', [$library['id']]);
        // The first one is the last in the table then.
        $this->observer()->executeStatement('UPDATE images SET updated_at = now() WHERE id = ?', [$pictures[0]]);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM images WHERE id = ? FOR UPDATE', [$pictures[0]])->free();

        $removal = $this->start(new ReadDueFeedsCommand());
        $this->assertWaitsAt('images', $removal);
        self::assertSame(
            array_slice($pictures, 1),
            $this->gate->fetchFirstColumn('SELECT id FROM images WHERE library_id = ? AND id <> ? ORDER BY id FOR UPDATE SKIP LOCKED', [$library['id'], $pictures[0]]),
        );
        $this->gate->commit();

        $this->assertAllComplete($removal);
        self::assertSame(0, $this->observer()->fetchOne('SELECT count(*) FROM images WHERE library_id = ?', [$library['id']]));
    }

    /**
     * A podcast whose episodes show a picture each.
     *
     * @return array{library: array{id: string, public_id: string}, show: array{id: string, public_id: string}, episodes: list<string>}
     */
    private function podcast(int $episodes, bool $subscribed): array
    {
        $library = $this->library('podcast');
        $this->observer()->executeStatement('UPDATE libraries SET kept = TRUE WHERE id = ?', [$library['id']]);
        $show = $this->insert('podcast_shows', ['library_id' => $library['id'], 'title' => 'Havnesnak']);
        if ($subscribed) {
            $this->insert('podcast_feeds', ['show_id' => $show['id'], 'library_id' => $library['id'], 'address' => self::FEED, 'address_digest' => hash('sha256', self::FEED)]);
        }
        $ids = [];
        for ($number = 1; $number <= $episodes; ++$number) {
            $image = $this->insert('images', ['path' => "images/podcast/{$library['id']}/{$number}.png", 'extension' => 'png', 'mime_type' => 'image/png', 'imageable_type' => 'podcast', 'library_id' => $library['id']]);
            $ids[] = $id = $this->insert('podcast_episodes', [
                'show_id' => $show['id'], 'library_id' => $library['id'], 'title' => "Nr. {$number}", 'condition' => 'awaited', 'date_source' => 'feed', 'cover_image_id' => $image['id'],
            ])['id'];
            $this->insert('podcast_enclosures', ['episode_id' => $id, 'show_id' => $show['id'], 'key' => "nr-{$number}", 'address' => "https://media.baander.app/{$number}.mp3"]);
        }

        return ['library' => $library, 'show' => $show, 'episodes' => $ids];
    }
}
