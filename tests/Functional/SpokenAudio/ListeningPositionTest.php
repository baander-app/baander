<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;

/** @phpstan-type State array{position: ?array{file: string, offsetMs: int, timeMs: int}, finishedAt: ?string, speed: ?float, updatedAt: ?string} */
final class ListeningPositionTest extends TestCase
{
    use BuildsAudiobookLibrary;

    private const int HOUR = 3_600_000;

    private User $member;
    private Library $library;
    private Audiobook $book;

    /** @var list<AudiobookFile> */
    private array $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->member);
        $this->book = $this->book($this->library, new BookFacts(title: 'Salt Road'), ['Salt Road/01.mp3', 'Salt Road/02.mp3', 'Salt Road/03.mp3'], length: self::HOUR);
        $this->files = $this->filesOf($this->book);
    }

    public function testThePlaceReportedByOneDeviceIsWhereAnotherContinues(): void
    {
        $stored = $this->report(1, 720_500, '2026-12-28T10:00:00Z');

        self::assertSame([
            'position' => ['file' => $this->files[1]->getPublicId()->toString(), 'offsetMs' => 720_500, 'timeMs' => self::HOUR + 720_500],
            'finishedAt' => null,
            'speed' => null,
            'updatedAt' => '2026-12-28T10:00:00+00:00',
        ], $stored);
        self::assertSame($stored, $this->state());
        self::assertSame([$stored], array_column($this->read('/api/audiobooks', $this->member), 'listening'));
        self::assertSame([$this->id($this->book)], $this->started());
        self::assertNull($this->state($this->createAdminUser())['position']);
    }

    public function testAnOlderReportChangesNothing(): void
    {
        $this->report(1, 40_000, '2026-12-28T10:00:00.500Z');

        self::assertSame(self::HOUR + 40_000, $this->time($this->report(0, 90_000, '2026-12-28T10:00:00.400Z')));
        self::assertNull($this->report(2, self::HOUR, '2026-12-28T09:00:00Z')['finishedAt']);
        self::assertSame(90_000, $this->time($this->report(0, 90_000, '2026-12-28T10:00:00.600Z')));
    }

    public function testAReportFromADeviceWhoseClockRunsAheadCountsAsNow(): void
    {
        $before = new DateTimeImmutable('-1 second');

        $stored = $this->report(1, 0, '2036-01-01T00:00:00Z');

        self::assertGreaterThanOrEqual($before, new DateTimeImmutable((string) $stored['updatedAt']));
        self::assertLessThanOrEqual(new DateTimeImmutable(), new DateTimeImmutable((string) $stored['updatedAt']));
    }

    #[TestWith([1, 0, false])]
    #[TestWith([2, self::HOUR - 61_000, false])]
    #[TestWith([2, self::HOUR - 50_000, true])]
    #[TestWith([2, 9 * self::HOUR, true])]
    public function testTheLastMinuteFinishesABook(int $file, int $offset, bool $finishes): void
    {
        $stored = $this->report($file, $offset, '2026-12-28T10:00:00Z');

        self::assertSame($finishes ? '2026-12-28T10:00:00+00:00' : null, $stored['finishedAt']);
        self::assertSame($finishes, $stored['position'] === null);
        self::assertSame($finishes ? [] : [$this->id($this->book)], $this->started());
    }

    public function testAFinishedBookThatIsPlayedAgainIsAStartedOne(): void
    {
        $this->report(2, self::HOUR, '2026-12-28T10:00:00Z');

        self::assertNotNull($this->report(0, 10_000, '2026-12-28T11:00:00Z')['finishedAt']);

        $again = $this->report(0, 40_000, '2026-12-28T11:00:30Z');
        self::assertSame([40_000, null], [$this->time($again), $again['finishedAt']]);
        self::assertSame([$this->id($this->book)], $this->started());
    }

    public function testTenSecondsDoNotStartABookButChangeThePlaceInAStartedOne(): void
    {
        self::assertSame(['position' => null, 'finishedAt' => null, 'speed' => null, 'updatedAt' => null], $this->report(0, 10_000, '2026-12-28T10:00:00Z'));
        self::assertSame([], $this->started());

        $this->report(1, 0, '2026-12-28T10:01:00Z');
        self::assertSame(10_000, $this->time($this->report(0, 10_000, '2026-12-28T10:02:00Z')));
    }

    public function testAShortRecordingIsNotFinishedWhenItBegins(): void
    {
        $short = $this->book($this->library, new BookFacts(title: 'Trailer'), ['Trailer.mp3'], length: 20_000);
        $path = '/api/audiobooks/' . $this->id($short) . '/position';
        $file = $this->filesOf($short)[0]->getPublicId()->toString();

        self::assertNull($this->send($path, ['file' => $file, 'offsetMs' => 5000, 'observedAt' => '2026-12-28T10:00:00Z'])['finishedAt']);
        self::assertNotNull($this->send($path, ['file' => $file, 'offsetMs' => 20_000, 'observedAt' => '2026-12-28T10:00:20Z'])['finishedAt']);
    }

    public function testAPlaceFollowsItsFileAndFallsBackToItsTimeWhenTheFileIsGone(): void
    {
        $this->report(1, 1000, '2026-12-28T10:00:00Z');

        $this->removeFromDisk($this->files[0]);
        self::assertSame(['file' => $this->files[1]->getPublicId()->toString(), 'offsetMs' => 1000, 'timeMs' => 1000], $this->state()['position']);

        $this->removeFromDisk($this->files[1]);
        self::assertSame(['file' => $this->files[2]->getPublicId()->toString(), 'offsetMs' => self::HOUR, 'timeMs' => self::HOUR], $this->state()['position']);

        $this->connection()->delete('audiobook_files', ['id' => $this->files[1]->getId()->toString()]);
        self::assertSame(self::HOUR, $this->time($this->state()));
    }

    public function testMarkingByHand(): void
    {
        $this->report(1, 0, '2026-12-28T10:00:00Z');

        $finished = $this->send($this->path() . '/finished', ['finished' => true]);
        self::assertNull($finished['position']);
        self::assertNotNull($finished['finishedAt']);
        self::assertSame([], $this->started());

        $reset = $this->send($this->path() . '/finished', ['finished' => false]);
        self::assertSame([null, null], [$reset['position'], $reset['finishedAt']]);

        // A report from before, which another device sends late, does not bring the place back.
        self::assertSame($reset, $this->report(1, 0, '2026-12-28T10:00:01Z'));
    }

    public function testASpeedBelongsToTheBookAndOutlivesItsPosition(): void
    {
        $default = $this->setting();
        self::assertSame(100, $default['value']);
        self::assertSame(1.15, $this->send($this->path() . '/speed', ['speed' => 1.15])['speed']);
        self::assertSame([], $this->started());

        $this->report(1, 0, '2026-12-28T10:00:00Z');
        $this->send($this->path() . '/finished', ['finished' => true]);
        self::assertSame(1.15, $this->send($this->path() . '/finished', ['finished' => false])['speed']);
        self::assertNull($this->send($this->path() . '/speed', ['speed' => null])['speed']);

        $path = '/api/user/settings/spoken_audio.speed_percent';
        self::assertSame(200, $this->authenticatedRequest('PUT', $path, $this->member, ['value' => 125])->getStatusCode());
        self::assertSame(125, $this->setting()['value']);
        self::assertSame(422, $this->authenticatedRequest('PUT', $path, $this->member, ['value' => 126])->getStatusCode());
    }

    public function testStartedBooksAreListedTheLastPlayedFirst(): void
    {
        $second = $this->book($this->library, new BookFacts(title: 'Winter Letters'), ['Winter Letters.mp3'], length: self::HOUR);
        $gone = $this->book($this->library, new BookFacts(title: 'The Stone Pier'), ['The Stone Pier.mp3'], length: self::HOUR);
        $foreign = $this->book($foreignLibrary = $this->library($this->member), new BookFacts(title: 'Foreign'), ['Foreign.mp3'], length: self::HOUR);
        $this->report(1, 0, '2026-12-28T10:00:00Z');
        foreach ([[$second, '11'], [$gone, '12'], [$foreign, '13']] as [$book, $hour]) {
            $this->send('/api/audiobooks/' . $this->id($book) . '/position', [
                'file' => $this->filesOf($book)[0]->getPublicId()->toString(),
                'offsetMs' => 40_000,
                'observedAt' => "2026-12-28T{$hour}:00:00Z",
            ]);
        }
        $this->removeFromDisk(...$this->filesOf($gone));
        $this->connection()->delete('user_library_access', ['library_id' => $foreignLibrary->getId()->toString()]);

        self::assertSame([$this->id($second), $this->id($this->book)], $this->started());
    }

    public function testInvalidReportsAreRefused(): void
    {
        $file = $this->files[0]->getPublicId()->toString();
        foreach ([
            ['file' => $file, 'offsetMs' => -1, 'observedAt' => '2026-12-28T10:00:00Z'],
            ['file' => $file, 'offsetMs' => 1, 'observedAt' => 'yesterday'],
            ['file' => 'short', 'offsetMs' => 1, 'observedAt' => '2026-12-28T10:00:00Z'],
            ['file' => $file, 'offsetMs' => 1],
        ] as $body) {
            self::assertSame(422, $this->put($this->path() . '/position', $body), json_encode($body, JSON_THROW_ON_ERROR));
        }
        foreach ([0.45, 1.02, 3.05, 'fast'] as $speed) {
            self::assertSame(422, $this->put($this->path() . '/speed', ['speed' => $speed]), (string) $speed);
        }
    }

    public function testOnlyBooksOfOpenLibrariesAndTheirOwnFilesTakeAReport(): void
    {
        $foreign = $this->book($this->library(), new BookFacts(title: 'Foreign'), ['Foreign.mp3']);
        $body = ['file' => $this->filesOf($foreign)[0]->getPublicId()->toString(), 'offsetMs' => 40_000, 'observedAt' => '2026-12-28T10:00:00Z'];

        self::assertSame(404, $this->put($this->path() . '/position', $body), 'A file of another book.');
        foreach ([$this->id($foreign), new PublicId()->toString()] as $book) {
            self::assertSame(404, $this->put("/api/audiobooks/{$book}/position", $body));
            self::assertSame(404, $this->put("/api/audiobooks/{$book}/finished", ['finished' => true]));
            self::assertSame(404, $this->put("/api/audiobooks/{$book}/speed", ['speed' => 1.5]));
        }
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM listening_positions'));
        foreach (['position', 'finished', 'speed'] as $route) {
            self::assertSame(401, $this->anonymousRequest('PUT', $this->path() . '/' . $route, [])->getStatusCode());
        }
    }

    /** @return State */
    private function report(int $file, int $offset, string $observedAt): array
    {
        return $this->send($this->path() . '/position', [
            'file' => $this->files[$file]->getPublicId()->toString(),
            'offsetMs' => $offset,
            'observedAt' => $observedAt,
        ]);
    }

    /** @return State */
    private function state(?User $reader = null): array
    {
        return $this->read($this->path(), $reader ?? $this->member)['listening'];
    }

    /** @param State $state */
    private function time(array $state): ?int
    {
        return $state['position']['timeMs'] ?? null;
    }

    /** @return list<string> */
    private function started(): array
    {
        return array_column($this->read('/api/user/continue-listening', $this->member), 'publicId');
    }

    /** @return array{value: int} */
    private function setting(): array
    {
        $settings = $this->read('/api/user/settings', $this->member);

        return array_column($settings['settings'] ?? $settings, null, 'key')['spoken_audio.speed_percent'];
    }

    private function path(): string
    {
        return '/api/audiobooks/' . $this->id($this->book);
    }

    private function id(Audiobook $book): string
    {
        return $book->getPublicId()->toString();
    }

    /** @return array<mixed> */
    private function read(string $path, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return State
     */
    private function send(string $path, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('PUT', $path, $this->member, $body), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function put(string $path, array $body): int
    {
        return $this->authenticatedRequest('PUT', $path, $this->member, $body)->getStatusCode();
    }
}
