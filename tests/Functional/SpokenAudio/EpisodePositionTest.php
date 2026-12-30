<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class EpisodePositionTest extends TestCase
{
    use BuildsPodcastLibrary;

    private const int HOUR = 3_600_000;

    private User $member;
    private Library $library;
    private PodcastShow $show;

    /** @var list<PodcastEpisode> the oldest first */
    private array $episodes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->podcastLibrary($this->member);
        $this->show = $this->show($this->library, 'Harbour Talk');
        foreach ([1, 2, 3, 4] as $number) {
            $this->episodes[] = $this->episode($this->show, "Episode {$number}", "2026-03-0{$number}", 1, $number);
        }
    }

    public function testThePlaceReportedByOneDeviceIsWhereAnotherContinues(): void
    {
        $id = $this->episodes[0]->getPublicId()->toString();

        $stored = $this->report(0, 720_500, '2026-12-28T10:00:00Z');

        self::assertSame(
            ['position' => ['file' => $id, 'offsetMs' => 720_500, 'timeMs' => 720_500], 'finishedAt' => null, 'speed' => null, 'updatedAt' => '2026-12-28T10:00:00+00:00'],
            $stored,
        );
        self::assertSame($stored, $this->read("/api/podcasts/episodes/{$id}")['listening']);
        self::assertSame(720_500, $this->report(0, 60_000, '2026-12-28T09:00:00Z')['position']['timeMs'] ?? null, 'An older report changes nothing.');
        self::assertSame([['Episode 1', false]], $this->continued());
        self::assertSame([], $this->read('/api/user/continue-listening'), 'That list is of audiobooks.');
    }

    #[TestWith([10_000, false, false])]
    #[TestWith([40_000, true, false])]
    #[TestWith([self::HOUR - 61_000, true, false])]
    #[TestWith([self::HOUR - 50_000, false, true])]
    public function testTheFirstSecondsStartNoEpisodeAndTheLastMinuteFinishesOne(int $offset, bool $isStarted, bool $isFinished): void
    {
        $stored = $this->report(0, $offset, '2026-12-28T10:00:00Z');

        self::assertSame([$isStarted, $isFinished], [$stored['position'] !== null, $stored['finishedAt'] !== null]);
        self::assertSame($isStarted ? [['Episode 1', false]] : [], $this->continued());
    }

    public function testMarkingByHand(): void
    {
        $this->report(0, 60_000, '2026-12-28T10:00:00Z');

        self::assertNotNull($this->mark(0, true)['finishedAt']);
        self::assertSame([], $this->continued());
        self::assertSame([null, null], [$this->mark(0, false)['finishedAt'], $this->mark(0, false)['position']]);
    }

    public function testAShowWithTheOldestFirstOffersTheEpisodeAfterTheLastFinishedOne(): void
    {
        $this->report(1, self::HOUR, '2026-12-28T10:00:00Z');
        self::assertSame([], $this->continued(), 'With the newest first only started episodes are offered.');

        $this->oldestFirst();
        self::assertSame([['Episode 3', true]], $this->continued());

        $this->report(2, 60_000, '2026-12-28T11:00:00Z');
        self::assertSame([['Episode 3', false]], $this->continued());

        // After the first one come two that were heard before.
        $this->report(2, self::HOUR, '2026-12-28T12:00:00Z');
        $this->report(0, self::HOUR, '2026-12-28T13:00:00Z');
        self::assertSame([['Episode 4', true]], $this->continued());

        $this->mark(3, true);
        self::assertSame([], $this->continued());
    }

    public function testTheNextEpisodeIsOneThatIsThere(): void
    {
        $this->oldestFirst();
        self::assertSame([], $this->continued(), 'A show that the member never heard offers nothing.');

        $this->report(0, self::HOUR, '2026-12-28T10:00:00Z');
        $this->removeFromDisk($this->episodes[1]);

        self::assertSame([['Episode 3', true]], $this->continued());
    }

    public function testWhatWasPlayedLastComesFirstAndOtherMembersAndLibrariesAreLeftOut(): void
    {
        $this->oldestFirst();
        $second = $this->show($this->library, 'Sea Notes', ['2026-02-01']);
        $foreign = $this->show($this->podcastLibrary(), 'Foreign', ['2026-02-01']);
        $this->report(0, self::HOUR, '2026-12-28T10:00:00Z');
        $sea = $this->podcasts()->findEpisodesNamed($second->getId(), ['Sea Notes/Of 2026-02-01'])[0];
        $this->send($sea, 60_000, '2026-12-28T11:00:00Z');

        self::assertSame([['Of 2026-02-01', false], ['Episode 2', true]], $this->continued());
        self::assertSame([], $this->read('/api/user/continue-listening/episodes', $this->createTestUser('other@baander.app')));
        $closed = $this->podcasts()->findEpisodesNamed($foreign->getId(), ['Foreign/Of 2026-02-01'])[0];
        self::assertSame(404, $this->statusOf($closed, ['file' => $closed->getPublicId()->toString(), 'offsetMs' => 60_000, 'observedAt' => '2026-12-28T10:00:00Z']));
    }

    public function testTheMarkStaysWhileTheFileIsGone(): void
    {
        $this->mark(0, true);
        $this->removeFromDisk($this->episodes[0]);
        self::assertSame(404, $this->statusOf($this->episodes[0], ['file' => $this->episodes[0]->getPublicId()->toString(), 'offsetMs' => 0, 'observedAt' => '2026-12-28T10:00:00Z']));

        $this->connection()->executeStatement('UPDATE library_file_index SET available = TRUE');

        self::assertNotNull($this->read('/api/podcasts/episodes/' . $this->episodes[0]->getPublicId()->toString())['listening']['finishedAt']);
    }

    public function testInvalidReportsAreRefused(): void
    {
        $id = $this->episodes[0]->getPublicId()->toString();
        $report = ['file' => $id, 'offsetMs' => 1000, 'observedAt' => '2026-12-28T10:00:00Z'];

        foreach ([['offsetMs' => -1], ['observedAt' => 'soon'], ['file' => 'x']] as $wrong) {
            self::assertSame(422, $this->statusOf($this->episodes[0], $wrong + $report));
        }
        self::assertSame(404, $this->statusOf($this->episodes[0], ['file' => $this->episodes[1]->getPublicId()->toString()] + $report));
    }

    private function oldestFirst(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/podcasts/shows/' . $this->show->getPublicId()->toString() . '/order', $this->member, ['oldestFirst' => true]), 200);
    }

    /** @return array<string, mixed> the stored state */
    private function report(int $episode, int $offset, string $observedAt): array
    {
        return $this->send($this->episodes[$episode], $offset, $observedAt);
    }

    /** @return array<string, mixed> the stored state */
    private function send(PodcastEpisode $episode, int $offset, string $observedAt): array
    {
        $id = $episode->getPublicId()->toString();

        return $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', "/api/podcasts/episodes/{$id}/position", $this->member, ['file' => $id, 'offsetMs' => $offset, 'observedAt' => $observedAt]),
            200,
            'data',
        )['data'];
    }

    /** @return array<string, mixed> the stored state */
    private function mark(int $episode, bool $finished): array
    {
        $path = '/api/podcasts/episodes/' . $this->episodes[$episode]->getPublicId()->toString() . '/finished';

        return $this->assertJsonResponse($this->authenticatedRequest('PUT', $path, $this->member, ['finished' => $finished]), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function statusOf(PodcastEpisode $episode, array $body): int
    {
        return $this->authenticatedRequest('PUT', '/api/podcasts/episodes/' . $episode->getPublicId()->toString() . '/position', $this->member, $body)->getStatusCode();
    }

    /** @return list<array{string, bool}> title, and whether the episode follows the last finished one */
    private function continued(): array
    {
        return array_map(static fn (array $episode): array => [$episode['title'], $episode['isNext']], $this->read('/api/user/continue-listening/episodes'));
    }

    /** @return array<array-key, mixed> */
    private function read(string $path, ?User $member = null): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member ?? $this->member), 200, 'data')['data'];
    }
}
