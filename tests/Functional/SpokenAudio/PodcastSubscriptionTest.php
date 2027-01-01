<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\SpokenAudio\SpokenMp3;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/** From the address of a podcast to its episodes and their files, and back to nothing. */
final class PodcastSubscriptionTest extends TestCase
{
    use FollowsPodcasts;

    private const string FEED = 'https://media.baander.app/havnesnak.xml?key=hemmelig';

    public function testAMemberSubscribesAndTheNewestEpisodesArrive(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $library = $this->keptLibrary($member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3], 'd' => ['Fyret', 4]]);
        foreach (['a', 'b', 'c', 'd'] as $guid) {
            $this->publisher->answers["https://media.baander.app/{$guid}.mp3"] = SpokenMp3::bytes($guid, ['title' => 'In the file'], 2400);
        }

        $show = $this->subscribe($member, $library, self::FEED, 201);

        self::assertSame([self::FEED], $this->publisher->asked);
        $this->deliver();

        self::assertSame(
            [['Fyret', 'kept', 'readable'], ['Broen', 'kept', 'readable'], ['Kajen', 'kept', 'readable'], ['Molen', 'none', 'awaited']],
            $this->connection()->fetchAllNumeric('SELECT title, state, condition FROM podcast_episodes JOIN podcast_enclosures ON episode_id = id ORDER BY published_at DESC'),
        );
        foreach ($this->connection()->fetchAllAssociative("SELECT path, public_id, size, hash FROM podcast_episodes WHERE condition = 'readable'") as $episode) {
            self::assertSame("{$library->getPath()->toString()}/{$episode['public_id']}.mp3", $episode['path']);
            self::assertSame([$episode['size'], $episode['hash']], [filesize($episode['path']), hash_file('xxh3', $episode['path'])]);
        }
        $subscriptions = $this->subscriptions($member);
        self::assertTrue($subscriptions['maySubscribe']);
        self::assertSame([['publicId' => $library->getPublicId()->toString(), 'name' => 'Podcasts']], $subscriptions['libraries']);
        self::assertSame([$show, 'Havnesnak', self::FEED, null], array_map(static fn (string $field): mixed => $subscriptions['subscriptions'][0][$field], ['show', 'title', 'address', 'failure']));
    }

    public function testEndingASubscriptionLeavesNothing(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $library = $this->keptLibrary($member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1]], '<image><url>https://media.baander.app/cover.png</url></image>');
        $this->publisher->answers['https://media.baander.app/a.mp3'] = SpokenMp3::bytes('a', [], 2400);
        $this->publisher->answers['https://media.baander.app/cover.png'] = self::png();
        $show = $this->subscribe($member, $library, self::FEED, 201);
        $this->deliver();
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM podcast_shows WHERE cover_image_id IS NOT NULL'));
        self::assertCount(1, self::files($library));

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', "/api/podcasts/shows/{$show}/subscription", $member));

        self::assertSame([], self::files($library));
        foreach (['podcast_shows', 'podcast_episodes', 'podcast_feeds', 'podcast_enclosures', 'library_file_index', 'images'] as $table) {
            self::assertSame(0, $this->connection()->fetchOne("SELECT count(*) FROM {$table}"), $table);
        }
    }

    public function testOnlyWhoSubscribedAndAdministratorsEndIt(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $other = $this->createTestUser('other@baander.app', 'Ghita Nørby');
        $stranger = $this->createTestUser('stranger@baander.app', 'Dirch Passer');
        $library = $this->keptLibrary($member, $other);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1]]);
        $show = $this->subscribe($member, $library, self::FEED, 201);
        $path = "/api/podcasts/shows/{$show}/subscription";

        self::assertSame('not_your_subscription', $this->refusal($this->authenticatedRequest('DELETE', $path, $other)));
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $path, $stranger), 404);
        $this->connection()->executeStatement('DELETE FROM user_library_access WHERE user_id = :member', ['member' => $member->getId()->toString()]);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $path, $member), 404);
        self::assertSame([], $this->subscriptions($member)['subscriptions']);
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM podcast_shows'));
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', $path, $this->createAdminUser()));
    }

    public function testTheSamePodcastIsAddedOnce(): void
    {
        $member = $this->createTestUser();
        $other = $this->createTestUser('other@baander.app');
        $library = $this->keptLibrary($member, $other);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1]]);
        $this->publisher->answers['https://havnesnak.baander.app/'] = '<html><head><link rel="alternate" type="application/rss+xml" href="' . self::FEED . '"></head></html>';
        $show = $this->subscribe($member, $library, 'havnesnak.baander.app', 201);

        self::assertSame($show, $this->subscribe($other, $library, 'http://MEDIA.baander.app/havnesnak.xml?key=hemmelig', 200));
        self::assertSame($show, $this->subscribe($other, $library, 'https://havnesnak.baander.app', 200));
        self::assertSame([], $this->subscriptions($other)['subscriptions']);
    }

    public function testAPodcastThatNamesAnotherAddressForItselfIsAddedOnce(): void
    {
        $member = $this->createTestUser();
        $library = $this->keptLibrary($member);
        $feed = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1]], '<itunes:new-feed-url xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">https://media.baander.app/havnesnak.xml?format=podcast</itunes:new-feed-url>');
        $this->publisher->answers['https://media.baander.app/havnesnak.xml'] = $this->publisher->answers['https://media.baander.app/havnesnak.xml?format=podcast'] = $feed;

        $show = $this->subscribe($member, $library, 'https://media.baander.app/havnesnak.xml', 201);

        self::assertSame($show, $this->subscribe($member, $library, 'https://media.baander.app/havnesnak.xml', 200));
        self::assertSame(['https://media.baander.app/havnesnak.xml?format=podcast'], array_column($this->subscriptions($member)['subscriptions'], 'address'));
    }

    #[TestWith(['Havnesnak', 'no_address'])]
    #[TestWith(['ftp://media.baander.app/a', 'no_address'])]
    #[TestWith(['https://ove:hemmelig@media.baander.app/a', 'needs_password'])]
    #[TestWith(['https://inside.baander.app/feed', 'not_public'])]
    #[TestWith(['https://media.baander.app/nothing', 'not_found'])]
    #[TestWith(['https://media.baander.app/gone', 'gone'])]
    #[TestWith(['https://media.baander.app/paid', 'refused'])]
    #[TestWith(['https://media.baander.app/broken', 'no_answer'])]
    #[TestWith(['https://media.baander.app/page', 'no_podcast'])]
    #[TestWith(['https://media.baander.app/inside', 'not_public'])]
    public function testARefusalSaysWhatIsWrong(string $address, string $reason): void
    {
        $member = $this->createTestUser();
        $library = $this->keptLibrary($member);
        $status = static fn (int $code): \Closure => static fn (): MockResponse => new MockResponse('', ['http_code' => $code]);
        $this->publisher->hosts['inside.baander.app'] = '192.168.1.10';
        $this->publisher->answers = [
            'https://media.baander.app/gone' => $status(410),
            'https://media.baander.app/paid' => $status(403),
            'https://media.baander.app/broken' => $status(503),
            'https://media.baander.app/page' => '<html><body>Ships</body></html>',
            'https://media.baander.app/inside' => '<html><head><link rel="alternate" type="application/rss+xml" href="https://inside.baander.app/feed"></head></html>',
        ];

        $response = $this->send($member, $library, $address);

        self::assertSame($reason, $this->refusal($response));
        self::assertStringNotContainsString('hemmelig', (string) $response->getContent());
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM podcast_shows'));
        self::assertNotContains('https://inside.baander.app/feed', $this->publisher->asked);
    }

    public function testWhoMaySubscribeAndWhere(): void
    {
        $member = $this->createTestUser();
        $kept = $this->keptLibrary($member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1]]);

        self::assertSame('library_not_kept', $this->refusal($this->send($member, $this->podcastLibrary($member), self::FEED)));
        $this->assertJsonResponse($this->send($this->createTestUser('stranger@baander.app'), $kept, self::FEED), 404);
        $this->assertJsonResponse($this->delegatedRequest('GET', '/api/podcasts/subscriptions', $member, ['library']), 403);
        $admin = $this->createSuperAdminUser();
        $this->setting($member, $admin);
        self::assertSame('subscribing_disabled', $this->refusal($this->send($member, $kept, self::FEED)));
        self::assertFalse($this->subscriptions($member)['maySubscribe']);
        self::assertSame([], $this->publisher->asked);
    }

    public function testALongPodcastIsThereWithItsNewestEpisodesAndTheOthersFollow(): void
    {
        $member = $this->createTestUser();
        $library = $this->keptLibrary($member);
        $episodes = [];
        for ($number = 1; $number <= 450; ++$number) {
            $episodes["nr-{$number}"] = ["Nr. {$number}", $number - 420];
        }
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', $episodes);

        $this->subscribe($member, $library, self::FEED, 201);

        self::assertSame(200, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'));
        $this->deliver();
        self::assertSame(450, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM podcast_feeds WHERE next_read_at <= now()'));
    }

    /** @return array<string, mixed> */
    private function subscriptions(User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/podcasts/subscriptions', $member), 200, 'data')['data'];
    }

    private function refusal(Response $response): string
    {
        $answer = $this->assertJsonResponse($response, 422);

        return $answer['error']['details']['reason'] ?? self::fail((string) $response->getContent());
    }

    private function setting(User $member, User $admin): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PUT', "/api/admin/users/{$member->getPublicId()->toString()}/settings/podcast.subscribe", $admin, ['value' => false]), 200);
    }
}
