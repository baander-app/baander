<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class MemberPodcastTest extends TestCase
{
    use BuildsPodcastLibrary;

    private const string SHOWS = '/api/podcasts/shows';
    private const string EPISODES = '/api/podcasts/episodes';

    private User $member;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->podcastLibrary($this->member);
    }

    public function testAMemberSeesTheShowsAndEpisodesOfOpenLibrariesThatAreThereAndPlay(): void
    {
        $harbour = $this->show($this->library, 'Harbour Talk', ['2026-03-01', '2026-03-08'], 'Bodil Kjer');
        $damaged = $this->episode($harbour, 'Damaged', '2026-03-15', condition: AudioCondition::Damaged);
        $gone = $this->show($this->library, 'Gone');
        $this->episode($gone, 'Gone', '2026-03-15', available: false);
        $broken = $this->show($this->library, 'Broken');
        $this->episode($broken, 'Error page', '2026-03-15', condition: AudioCondition::Damaged);
        $foreign = $this->show($this->podcastLibrary(), 'Foreign', ['2026-03-15']);

        $response = $this->authenticatedRequest('GET', self::SHOWS, $this->member);
        $page = $this->assertJsonResponse($response, 200, 'data');

        self::assertSame([[
            'publicId' => $this->id($harbour), 'title' => 'Harbour Talk', 'author' => 'Bodil Kjer', 'episodeCount' => 2, 'latestOn' => '2026-03-08', 'latestYear' => 2026,
            'coverUrl' => null, 'libraryPublicId' => $this->library->getPublicId()->toString(),
        ]], $page['data']);
        self::assertSame(['Of 2026-03-08', 'Of 2026-03-01'], $this->titles(self::EPISODES));
        self::assertSame(['Of 2026-03-08'], $this->titles(self::EPISODES . '?limit=1'));
        self::assertSame(['Of 2026-03-01'], $this->titles(self::EPISODES . '?limit=1&page=2'));
        foreach ([$this->path($gone), $this->path($gone) . '/episodes', $this->path($broken), $this->path($broken) . '/episodes', $this->path($foreign), $this->path($foreign) . '/episodes', $this->path($damaged)] as $path) {
            self::assertSame(404, $this->statusOf('GET', $path), $path);
        }
        foreach ([self::SHOWS, $this->path($harbour), $this->path($harbour) . '/episodes', self::EPISODES, '/api/user/continue-listening/episodes'] as $path) {
            self::assertSame(401, $this->anonymousRequest('GET', $path)->getStatusCode(), $path);
            // The address of a paid feed holds the key of the subscriber, and paths name the server's folders.
            self::assertDoesNotMatchRegularExpression('/private-key|\.mp3/', (string) $this->authenticatedRequest('GET', $path, $this->member)->getContent());
        }
    }

    public function testShowsAreFoundByTitleAndAuthorAndOrdered(): void
    {
        $this->show($this->library, 'Harbour Talk', ['2026-03-08'], 'Søren Holm');
        $this->show($this->library, 'Sea Notes', ['2026-03-15', '2025-01-01'], 'Bodil Kjer');
        $second = $this->podcastLibrary($this->member);
        $this->show($second, 'Tower', ['2026-03-01']);

        self::assertSame(['Harbour Talk', 'Sea Notes', 'Tower'], $this->titles(self::SHOWS));
        self::assertSame(['Tower', 'Sea Notes', 'Harbour Talk'], $this->titles(self::SHOWS . '?sort=title_desc'));
        self::assertSame(['Sea Notes', 'Harbour Talk', 'Tower'], $this->titles(self::SHOWS . '?sort=latest_desc'));
        self::assertSame(['Harbour Talk'], $this->titles(self::SHOWS . '?q=soeren'));
        self::assertSame(['Tower'], $this->titles(self::SHOWS . '?library=' . $second->getPublicId()->toString()));
        self::assertSame(['Of 2026-03-15'], $this->titles(self::EPISODES . '?q=kjer+2026'));
        self::assertSame(['Of 2026-03-01'], $this->titles(self::EPISODES . '?library=' . $second->getPublicId()->toString()));
    }

    public function testAnEpisodeWithItsChaptersAndTheYearAloneWhenNothingNamesTheDay(): void
    {
        $show = $this->show($this->library, 'Harbour Talk');
        $episode = $this->episode($show, 'The Old Pier', '2026-01-01', 2, 7, source: DateSource::Year);
        $this->podcasts()->replaceChapters($episode, [new Chapter('Arrival', 0, 20_000), new Chapter(null, 20_000, Chapter::OPEN_END)]);

        $detail = $this->read($this->path($episode));

        self::assertSame([null, 2026, 2, 7, 3_600_000, 'Notes on The Old Pier.'], [$detail['publishedOn'], $detail['year'], $detail['season'], $detail['number'], $detail['durationMs'], $detail['description']]);
        self::assertSame(['publicId' => $this->id($show), 'title' => 'Harbour Talk'], $detail['show']);
        $read = $this->read($this->path($show));
        self::assertSame([null, 2026], [$read['latestOn'], $read['latestYear']]);
        self::assertSame([['title' => 'Arrival', 'startMs' => 0, 'endMs' => 20_000], ['title' => null, 'startMs' => 20_000, 'endMs' => 3_600_000]], $detail['chapters']);
        self::assertSame(['position' => null, 'finishedAt' => null, 'speed' => null, 'updatedAt' => null], $detail['listening']);
    }

    public function testTheTimeOfAFileIsNoDayForMembers(): void
    {
        $show = $this->show($this->library, 'Harbour Talk');
        $episode = $this->episode($show, 'The Old Pier', '2026-12-01', source: DateSource::File);

        self::assertSame([null, 2026], [$this->read($this->path($episode))['publishedOn'], $this->read(self::EPISODES)[0]['year']]);
        self::assertSame([null, 2026], [$this->read($this->path($show))['latestOn'], $this->read($this->path($show))['latestYear']]);
        self::assertNull($this->read(self::EPISODES)[0]['publishedOn']);
    }

    public function testAShowTurnedToOldestFirstStaysSoForTheMemberOnEveryDevice(): void
    {
        $show = $this->show($this->library, 'Harbour Talk', ['2026-03-01', '2026-03-15', '2026-03-08']);
        $other = $this->createTestUser('other@baander.app');
        $this->grant($other, $this->library);

        self::assertSame(['Of 2026-03-15', 'Of 2026-03-08', 'Of 2026-03-01'], $this->titles($this->path($show) . '/episodes'));
        self::assertSame(['oldestFirst' => true, 'speed' => null, 'notify' => false], $this->put($this->path($show) . '/order', ['oldestFirst' => true]));

        self::assertSame(['Of 2026-03-01', 'Of 2026-03-08', 'Of 2026-03-15'], $this->titles($this->path($show) . '/episodes'));
        self::assertSame(['Of 2026-03-08'], $this->titles($this->path($show) . '/episodes?q=08'));
        self::assertSame(['Of 2026-03-15', 'Of 2026-03-08', 'Of 2026-03-01'], $this->titles($this->path($show) . '/episodes', $other));
        self::assertSame(['oldestFirst' => true, 'speed' => 1.25, 'notify' => false], $this->put($this->path($show) . '/speed', ['speed' => 1.25]));
        self::assertSame(['oldestFirst' => false, 'speed' => 1.25, 'notify' => false], $this->put($this->path($show) . '/order', ['oldestFirst' => false]));
        self::assertSame(['oldestFirst' => false, 'speed' => 1.25, 'notify' => false], $this->read($this->path($show))['choice']);
    }

    public function testEachChoiceForAShowLeavesTheOthersAlone(): void
    {
        $show = $this->show($this->library, 'Harbour Talk', ['2026-03-01']);

        $this->put($this->path($show) . '/messages', ['notify' => true]);
        $this->put($this->path($show) . '/order', ['oldestFirst' => true]);
        $this->put($this->path($show) . '/speed', ['speed' => 1.5]);

        self::assertSame(['oldestFirst' => true, 'speed' => 1.5, 'notify' => true], $this->read($this->path($show))['choice']);
        self::assertSame(['oldestFirst' => true, 'speed' => 1.5, 'notify' => false], $this->put($this->path($show) . '/messages', ['notify' => false]));
    }

    public function testAShowWithAnEpisodeOfAnUnknownDayIsOrderedBySeasonAndNumber(): void
    {
        $show = $this->show($this->library, 'Harbour Talk');
        $this->episode($show, 'Second', '2026-03-01', 1, 2);
        $this->episode($show, 'Tenth', '2026-02-01', 1, 10);
        $this->episode($show, 'Next season', '2026-01-01', 2, 1);
        $this->episode($show, 'Trailer 10', '2025-01-01');
        $undated = $this->episode($show, 'Trailer 9', '2025-01-01', source: DateSource::Year);

        self::assertSame(['Next season', 'Tenth', 'Second', 'Trailer 10', 'Trailer 9'], $this->titles($this->path($show) . '/episodes'));

        // What members do not see does not turn the order around, and a scan that finds the file gone brings it back.
        $this->removeFromDisk($undated);
        $this->episode($show, 'Error page', '2026-12-28', condition: AudioCondition::Damaged, source: DateSource::File);
        self::assertSame(['Second', 'Tenth', 'Next season', 'Trailer 10'], $this->titles($this->path($show) . '/episodes'));
    }

    public function testASpeedSetForAShowHoldsForEachOfItsEpisodes(): void
    {
        $show = $this->show($this->library, 'Harbour Talk', ['2026-03-01', '2026-03-08']);
        $this->show($this->library, 'Sea Notes', ['2026-02-01']);

        $this->put($this->path($show) . '/speed', ['speed' => 1.5]);

        self::assertSame([1.5, 1.5, null], array_column(array_column($this->read(self::EPISODES), 'listening'), 'speed'));
        self::assertSame(['oldestFirst' => false, 'speed' => null, 'notify' => false], $this->put($this->path($show) . '/speed', ['speed' => null]));
        self::assertSame(422, $this->statusOf('PUT', $this->path($show) . '/speed', ['speed' => 1.52]));
        self::assertSame(422, $this->statusOf('PUT', $this->path($show) . '/order', ['oldestFirst' => 'maybe']));
        $foreign = $this->show($this->podcastLibrary(), 'Foreign', ['2026-03-01']);
        self::assertSame(404, $this->statusOf('PUT', $this->path($foreign) . '/speed', ['speed' => 1.5]));
        self::assertSame(404, $this->statusOf('PUT', $this->path($foreign) . '/order', ['oldestFirst' => true]));
        self::assertSame(404, $this->statusOf('PUT', $this->path($foreign) . '/messages', ['notify' => true]));
        self::assertSame(422, $this->statusOf('PUT', $this->path($show) . '/messages', ['notify' => 'maybe']));
    }

    #[TestWith([self::SHOWS . '?sort=added'])]
    #[TestWith([self::SHOWS . '?limit=101'])]
    #[TestWith([self::SHOWS . '?library=x'])]
    #[TestWith([self::EPISODES . '?page=0'])]
    #[TestWith([self::EPISODES . '?library=x'])]
    public function testInvalidParametersAreRefused(string $path): void
    {
        self::assertSame(400, $this->statusOf('GET', $path));
    }

    /** @return list<string> */
    private function titles(string $path, ?User $member = null): array
    {
        return array_column($this->read($path, $member), 'title');
    }

    /** @return array<array-key, mixed> */
    private function read(string $path, ?User $member = null): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member ?? $this->member), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function put(string $path, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('PUT', $path, $this->member, $body), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function statusOf(string $method, string $path, array $body = []): int
    {
        return $this->authenticatedRequest($method, $path, $this->member, $body)->getStatusCode();
    }

    private function path(PodcastShow|PodcastEpisode $item): string
    {
        return ($item instanceof PodcastShow ? self::SHOWS : self::EPISODES) . '/' . $this->id($item);
    }

    private function id(PodcastShow|PodcastEpisode $item): string
    {
        return $item->getPublicId()->toString();
    }
}
