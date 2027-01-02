<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Notification\Application\DTO\CreateNotificationCommand;
use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\SpokenAudio\Domain\Event\NewEpisodesArrived;
use App\SpokenAudio\Infrastructure\Doctrine\SpokenAudioLibraryDeletion;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Functional\TestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** From an episode that a publisher adds to the message of a member who wants to know. */
final class NewEpisodesTest extends TestCase
{
    use FollowsPodcasts;

    private const string FEED = 'https://media.baander.app/havnesnak.xml?key=hemmelig';
    private const array FIRST = ['a' => ['Molen', 1], 'b' => ['Kajen', 2]];

    public function testAMemberReadsOfANewEpisodeAndOpensIt(): void
    {
        [$member, , $show] = $this->subscribed();
        $this->wants($member, $show);

        $this->publishes([...self::FIRST, 'c' => ['Broen &amp; tågen', 3]]);

        $episode = $this->connection()->fetchOne("SELECT public_id FROM podcast_episodes WHERE title = 'Broen & tågen'");
        self::assertSame([['podcasts', 'Havnesnak', 'Broen & tågen', ['show' => $show, 'episode' => $episode]]], $this->messages($member));
        // The next readings find nothing new.
        $this->publishes([...self::FIRST, 'c' => ['Broen', 3]]);
        self::assertCount(1, $this->messages($member));
    }

    /** Publishers write the address into their texts, also that of a subscriber. */
    public function testNoMessageHoldsTheAddressOfTheFeed(): void
    {
        [$member, , $show] = $this->subscribed();
        $this->wants($member, $show);

        $this->publishes([...self::FIRST, 'c' => ['Broen ' . self::FEED, 3]], relay: false, title: 'Havnesnak ' . self::FEED);

        $events = json_encode($this->connection()->fetchAllAssociative("SELECT * FROM domain_event_outbox WHERE event_name = 'podcast.new_episodes'"), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Broen', $events);
        self::assertStringNotContainsString('hemmelig', $events);
        $this->relay();
        self::assertSame([['Havnesnak', 'Broen']], array_map(static fn (array $message): array => [$message[1], $message[2]], $this->messages($member)));
    }

    public function testSeveralEpisodesAreOneMessageAboutTheShow(): void
    {
        [$member, , $show] = $this->subscribed();
        $this->wants($member, $show);

        $this->publishes([...self::FIRST, 'c' => ['Broen', 3], 'e' => ['Fyret', 5], 'd' => ['Tårnet', 4]]);

        self::assertSame([['podcasts', 'Havnesnak', '3 new episodes, the newest: Fyret', ['show' => $show, 'episode' => null]]], $this->messages($member));
    }

    public function testWhatIsNotNewBringsNoMessage(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $library = $this->keptLibrary($member);
        // More than the member waits for, so that a worker files the rest.
        $many = [];
        for ($number = 1; $number <= 250; ++$number) {
            $many["nr-{$number}"] = ["Nr. {$number}", $number - 260];
        }
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', $many);
        $show = $this->subscribe($member, $library, self::FEED, 201);
        $this->wants($member, $show);
        // One more comes out before the worker files the rest.
        $many['nr-251'] = ['Nr. 251', -9];
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', $many);
        $this->deliver();
        $this->relay();
        self::assertSame(251, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'));
        self::assertSame([], $this->messages($member), 'The first filing.');

        $this->publishes([...$many, 'older' => ['Fra arkivet', -400]]);
        self::assertSame([], $this->messages($member), 'An older one.');
        $this->publishes([...$many, 'nr-3' => ['Nr. 3, rettet', 5]]);
        self::assertSame([], $this->messages($member), 'A corrected one.');
    }

    public function testOnlyThoseReadOfItWhoWantToAndWhoCanOpenTheLibrary(): void
    {
        [$member, $library, $show] = $this->subscribed();
        [$silent, $former, $undecided] = [$this->createTestUser('a@baander.app'), $this->createTestUser('b@baander.app'), $this->createTestUser('c@baander.app')];
        foreach ([$silent, $former, $undecided] as $other) {
            $this->grant($other, $library);
        }
        foreach ([$member, $former, $undecided] as $one) {
            $this->wants($one, $show);
        }
        $this->wants($undecided, $show, false);
        $this->connection()->executeStatement('DELETE FROM user_library_access WHERE user_id = ?', [$former->getId()->toString()]);

        $this->publishes([...self::FIRST, 'c' => ['Broen', 3]]);

        self::assertSame([1, 0, 0, 0], array_map(fn (User $user): int => count($this->messages($user)), [$member, $silent, $former, $undecided]));
    }

    public function testAnAccountThatIsGoneHoldsUpNobody(): void
    {
        [$member, , $show] = $this->subscribed();
        $this->wants($member, $show);
        $this->publishes([...self::FIRST, 'c' => ['Broen', 3]], relay: false);
        $this->connection()->executeStatement('DELETE FROM users WHERE id = ?', [$member->getId()->toString()]);
        // The relay is a process of its own, which has not loaded the account.
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->relay();

        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM notifications'));
    }

    /** The library goes in parts, and the episodes of the first one are in the feed still. */
    public function testAReadingBetweenTwoPartsOfADeletionBringsNoMessage(): void
    {
        [$member, $library, $show] = $this->subscribed();
        $this->wants($member, $show);
        $deletion = static::getContainer()->get(SpokenAudioLibraryDeletion::class);
        $this->connection()->executeStatement("UPDATE libraries SET claim_id = gen_random_uuid(), claim_kind = 'delete', claim_expires_at = now() + INTERVAL '1 hour' WHERE id = ?", [$library->getId()->toString()]);
        $this->connection()->transactional(static fn (): mixed => $deletion->lockSome($library->getId(), 100)?->__invoke());
        $left = fn (): array => array_map($this->connection()->fetchOne(...), ['SELECT count(*) FROM podcast_shows', 'SELECT count(*) FROM podcast_episodes']);
        self::assertSame([1, 0], $left());

        $this->publishes([...self::FIRST, 'c' => ['Broen', 3]]);

        self::assertSame([1, 0], $left());
        self::assertSame([], $this->messages($member));
    }

    /** @return array{User, Library, string} the member, the library and the public ID of the show */
    private function subscribed(): array
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $library = $this->keptLibrary($member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', self::FIRST);
        $show = $this->subscribe($member, $library, self::FEED, 201);
        $this->deliver();

        return [$member, $library, $show];
    }

    private function wants(User $member, string $show, bool $notify = true): void
    {
        $choice = $this->assertJsonResponse($this->authenticatedRequest('PUT', "/api/podcasts/shows/{$show}/messages", $member, ['notify' => $notify]), 200, 'data')['data'];

        self::assertSame(['oldestFirst' => false, 'speed' => null, 'notify' => $notify], $choice);
    }

    /** @param array<string, array{string, int}> $episodes what the feed says now */
    private function publishes(array $episodes, bool $relay = true, string $title = 'Havnesnak'): void
    {
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed($title, $episodes);
        $this->connection()->executeStatement("UPDATE podcast_feeds SET next_read_at = now() - INTERVAL '1 minute'");
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        $this->deliver();
        if ($relay) {
            $this->relay();
        }
    }

    /** What the notification bridge dispatches once the outbox relays the events. */
    private function relay(): void
    {
        foreach ($this->connection()->fetchFirstColumn("DELETE FROM domain_event_outbox WHERE event_name = 'podcast.new_episodes' RETURNING payload") as $payload) {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateNotificationCommand(NewEpisodesArrived::class, json_decode($payload, true, flags: JSON_THROW_ON_ERROR), 'podcast.new_episodes'));
        }
    }

    /** @return list<array{string, string, string, ?array{show: string, episode: ?string}}> category, title, text and what it is about */
    private function messages(User $member): array
    {
        $messages = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/notifications/', $member), 200, 'data')['data'];

        return array_map(static fn (array $message): array => [$message['category'], $message['title'], $message['body'], $message['podcast']], $messages);
    }
}
