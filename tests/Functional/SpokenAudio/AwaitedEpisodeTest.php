<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\SpokenAudio\SpokenMp3;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/** An episode whose file is not on the server, as a member sees and plays it. */
final class AwaitedEpisodeTest extends TestCase
{
    use FollowsPodcasts;

    private const string FEED = 'https://media.baander.app/havnesnak.xml?key=hemmelig';

    private User $member;
    private Library $library;
    private string $show;

    /** @var array<string, string> public IDs by title */
    private array $episodes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser(name: 'Ghita Nørby');
    }

    public function testItIsInTheListsLikeTheOthers(): void
    {
        $this->follow();

        $listed = $this->get("/api/podcasts/shows/{$this->show}/episodes")['data'];
        self::assertSame([['Fyret', true], ['Broen', true], ['Kajen', true], ['Molen', false]], array_map(static fn (array $episode): array => [$episode['title'], $episode['hasFile']], $listed));
        self::assertNull($listed[3]['durationMs']);
        self::assertSame(4, $this->get('/api/podcasts/shows')['data'][0]['episodeCount']);
        self::assertSame(['Molen'], array_column($this->get('/api/podcasts/episodes?q=molen')['data'], 'title'));
        self::assertFalse($this->get("/api/podcasts/episodes/{$this->episodes['Molen']}")['data']['hasFile']);
        $show = $this->get("/api/podcasts/shows/{$this->show}")['data'];
        self::assertSame(['isOwn' => true, 'unansweredSince' => null], $show['feed']);

        $this->connection()->executeStatement("UPDATE podcast_feeds SET failures = 9, failure = 'not_found', failing_since = now() - INTERVAL '8 days'");
        self::assertNotNull($this->get("/api/podcasts/shows/{$this->show}")['data']['feed']['unansweredSince']);
    }

    public function testNobodyElseLearnsTheAddresses(): void
    {
        $this->follow();
        $other = $this->createTestUser('other@baander.app', 'Ove Sprogøe');
        $this->grant($other, $this->library);

        $answers = '';
        foreach (['/api/podcasts/shows', "/api/podcasts/shows/{$this->show}", "/api/podcasts/shows/{$this->show}/episodes", '/api/podcasts/episodes', '/api/podcasts/subscriptions', "/api/podcasts/episodes/{$this->episodes['Molen']}", "/api/podcasts/episodes/{$this->episodes['Molen']}/file"] as $path) {
            $answers .= (string) json_encode($this->get($path, $other), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        self::assertStringNotContainsString('hemmelig', $answers);
        self::assertStringNotContainsString('media.baander.app', $answers);
        self::assertFalse($this->get("/api/podcasts/shows/{$this->show}", $other)['data']['feed']['isOwn']);
    }

    public function testItPlaysOnceItsFileIsThere(): void
    {
        $this->follow();
        $molen = $this->episodes['Molen'];
        $file = "/api/podcasts/episodes/{$molen}/file";
        $conflict = $this->assertJsonResponse($this->authenticatedRequest('GET', "/api/spoken-items/{$molen}", $this->member), 409);
        self::assertSame('file_awaited', $conflict['error']['details']['reason']);
        self::assertSame(['state' => 'none', 'percent' => null, 'failure' => null], $this->get($file)['data']);

        $asked = $this->assertJsonResponse($this->authenticatedRequest('POST', $file, $this->member), 202, 'data');
        self::assertSame('asked', $asked['data']['state']);
        $this->deliver();

        self::assertSame(['state' => 'kept', 'percent' => null, 'failure' => null], $this->get($file)['data']);
        self::assertSame('Molen', $this->get("/api/spoken-items/{$molen}")['data']['title']);
        self::assertGreaterThan(2000, $this->get("/api/podcasts/episodes/{$molen}")['data']['durationMs']);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $file, $this->member), 200, 'data');
    }

    public function testAFailureSaysWhyAndAskingAgainBeginsAnew(): void
    {
        $this->follow();
        $file = "/api/podcasts/episodes/{$this->episodes['Molen']}/file";
        $answer = $this->publisher->answers['https://media.baander.app/molen.mp3'];
        $this->publisher->answers['https://media.baander.app/molen.mp3'] = static fn (): MockResponse => new MockResponse('', ['http_code' => 404]);
        $this->authenticatedRequest('POST', $file, $this->member);
        $this->deliver();
        self::assertSame(['state' => 'failed', 'percent' => null, 'failure' => 'not_found'], $this->get($file)['data']);

        $this->publisher->answers['https://media.baander.app/molen.mp3'] = $answer;
        $this->assertJsonResponse($this->authenticatedRequest('POST', $file, $this->member), 202, 'data');
        $this->deliver();

        self::assertSame('kept', $this->get($file)['data']['state']);
    }

    public function testAKeptFileThatDisappearedComesAgain(): void
    {
        $this->follow();
        $fyret = $this->episodes['Fyret'];
        unlink($this->connection()->fetchOne('SELECT path FROM podcast_episodes WHERE public_id = ?', [$fyret]));

        $this->assertJsonResponse($this->authenticatedRequest('GET', "/api/spoken-items/{$fyret}", $this->member), 409);
        $this->assertJsonResponse($this->authenticatedRequest('POST', "/api/podcasts/episodes/{$fyret}/file", $this->member), 202, 'data');
        $this->deliver();

        $this->assertJsonResponse($this->authenticatedRequest('GET', "/api/spoken-items/{$fyret}", $this->member), 200);
    }

    public function testMarksAndPlacesDoNotNeedTheFile(): void
    {
        $this->follow();
        $molen = $this->episodes['Molen'];
        $path = "/api/podcasts/episodes/{$molen}/finished";

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $path, $this->member, ['finished' => true]), 200);
        self::assertNotNull($this->get("/api/podcasts/episodes/{$molen}")['data']['listening']['finishedAt']);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $path, $this->member, ['finished' => false]), 200);
        self::assertNull($this->get("/api/podcasts/episodes/{$molen}")['data']['listening']['finishedAt']);
    }

    public function testWhoCannotOpenTheLibraryLearnsNothing(): void
    {
        $this->follow();
        $stranger = $this->createTestUser('stranger@baander.app', 'Dirch Passer');
        $molen = $this->episodes['Molen'];

        foreach ([['GET', "/api/podcasts/episodes/{$molen}/file"], ['POST', "/api/podcasts/episodes/{$molen}/file"], ['GET', "/api/spoken-items/{$molen}"]] as [$method, $path]) {
            $this->assertJsonResponse($this->authenticatedRequest($method, $path, $stranger), 404);
        }
        self::assertSame('none', $this->connection()->fetchOne("SELECT state FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id WHERE title = 'Molen'"));
    }

    private function follow(): void
    {
        $this->library = $this->keptLibrary($this->member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['molen' => ['Molen', 1], 'kajen' => ['Kajen', 2], 'broen' => ['Broen', 3], 'fyret' => ['Fyret', 4]]);
        foreach (['molen', 'kajen', 'broen', 'fyret'] as $guid) {
            $this->publisher->answers["https://media.baander.app/{$guid}.mp3"] = SpokenMp3::bytes($guid);
        }
        $this->show = $this->subscribe($this->member, $this->library, self::FEED, 201);
        $this->deliver();
        $this->episodes = $this->connection()->fetchAllKeyValue('SELECT title, public_id FROM podcast_episodes');
    }

    /** @return array<string, mixed> */
    private function get(string $path, ?User $member = null): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member ?? $this->member), 200, 'data');
    }
}
