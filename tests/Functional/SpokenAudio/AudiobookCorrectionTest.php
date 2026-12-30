<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** The routes under /api/admin/audiobooks and the `app:audiobook:*` commands run the same use cases. */
final class AudiobookCorrectionTest extends TestCase
{
    use BuildsAudiobookLibrary;

    private const string ROOT = '/api/admin/audiobooks/';

    private User $administrator;
    private Library $library;
    private Audiobook $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = $this->createAdminUser();
        $this->library = $this->library();
        $this->book = $this->book(
            $this->library,
            new BookFacts(title: 'Salt Road', authors: ['Bodil Kjer'], series: 'Tides', place: '2'),
            ['Salt Road/01.mp3', 'Salt Road/02.mp3', 'Salt Road/03.mp3'],
        );
    }

    public function testMembersCannotCorrectAnything(): void
    {
        $member = $this->createTestUser();
        foreach ([
            ['GET', $this->id($this->book), []],
            ['PATCH', $this->id($this->book), ['title' => 'Mine']],
            ['POST', $this->id($this->book) . '/join', ['audiobook' => $this->id($this->book)]],
            ['POST', $this->id($this->book) . '/split', ['files' => [$this->id($this->book)]]],
            ['POST', $this->id($this->book) . '/cover', []],
            ['GET', 'review', []],
        ] as [$method, $path, $body]) {
            self::assertSame(403, $this->authenticatedRequest($method, self::ROOT . $path, $member, $body)->getStatusCode(), "$method $path");
        }
    }

    public function testCorrectingChangesTheGivenFieldsAndLocksThem(): void
    {
        $corrected = $this->patch(['title' => ' Saltvejen ', 'authors' => ['Bodil Kjer', '', 'Ove Sprogøe'], 'year' => 2004]);

        self::assertSame(['Saltvejen', ['Bodil Kjer', 'Ove Sprogøe'], 2004, 'Tides', '2'], [$corrected['title'], $corrected['authors'], $corrected['year'], $corrected['series'], $corrected['seriesPlace']]);
        self::assertSame(['title', 'authors', 'year'], $corrected['corrected']);

        $placed = $this->json('app:audiobook:correct', ['book' => $this->id($this->book), '--series-place' => '2.5', '--narrator' => ['Dirch Passer', 'Kirsten Walther'], '--year' => '']);
        self::assertSame(['Tides', '2.5', ['Dirch Passer', 'Kirsten Walther'], null], [$placed['series'], $placed['seriesPlace'], $placed['narrators'], $placed['year']]);
        self::assertSame(['title', 'authors', 'narrators', 'series', 'year'], $placed['corrected']);

        $empty = $this->patch(['series' => null, 'authors' => []]);
        self::assertSame([null, null, []], [$empty['series'], $empty['seriesPlace'], $empty['authors']]);
    }

    public function testImpossibleCorrectionsAreRefused(): void
    {
        foreach ([['title' => ' '], ['title' => null], ['year' => 26], ['year' => 'soon'], ['series' => null, 'seriesPlace' => '3'], ['authors' => [1]], []] as $body) {
            $response = $body === []
                ? $this->raw('PATCH', $this->id($this->book), '{}')
                : $this->authenticatedRequest('PATCH', self::ROOT . $this->id($this->book), $this->administrator, $body)->getStatusCode();
            self::assertSame(422, $response, json_encode($body, JSON_THROW_ON_ERROR));
        }
        foreach ([['title' => str_repeat('ø', 501)], ['authors' => ['Bodil Kjer', str_repeat('a', 501)]], ['seriesPlace' => str_repeat('1', 501)], ['description' => str_repeat('a', 20_001)]] as $body) {
            $refusal = $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::ROOT . $this->id($this->book), $this->administrator, $body), 422);
            self::assertStringContainsString('at most', json_encode($refusal, JSON_THROW_ON_ERROR), array_key_first($body));
        }
        self::assertSame(str_repeat('ø', 500), $this->patch(['title' => str_repeat('ø', 500)])['title']);
        $this->patch(['title' => 'Salt Road']);
        $tooLong = $this->console('app:audiobook:correct', ['book' => $this->id($this->book), '--title' => str_repeat('a', 501)]);
        self::assertSame(Command::INVALID, $tooLong->getStatusCode());
        self::assertStringContainsString('at most', $tooLong->getErrorOutput() . $tooLong->getDisplay());
        self::assertSame(Command::INVALID, $this->console('app:audiobook:correct', ['book' => $this->id($this->book)])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:audiobook:correct', ['book' => $this->id($this->book), '--title' => ''])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('PATCH', self::ROOT . new PublicId()->toString(), $this->administrator, ['title' => 'x'])->getStatusCode());
        self::assertSame('Salt Road', $this->audiobooks()->find($this->book->getId())?->getFacts()->title);
    }

    public function testJoiningTwoBooksKeepsTheFirstOne(): void
    {
        $second = $this->book($this->library, new BookFacts(title: 'Salt Road Part Two'), ['Salt Road B/01.mp3', 'Salt Road B/02.mp3']);

        $answer = $this->post($this->id($this->book) . '/join', ['audiobook' => $this->id($second)]);

        self::assertSame($this->id($this->book), $answer['publicId']);
        self::assertSame(
            ['Salt Road/01.mp3', 'Salt Road/02.mp3', 'Salt Road/03.mp3', 'Salt Road B/01.mp3', 'Salt Road B/02.mp3'],
            array_column($answer['files'], 'path'),
        );
        self::assertSame(['Salt Road', 300_000, [1, 2, 3, 4, 5]], [$answer['title'], $answer['durationMs'], array_column($answer['files'], 'position')]);
        self::assertNull($this->audiobooks()->find($second->getId()));
    }

    public function testAMemberWhoFinishedTheFirstHalfOpensTheJoinedBookAtTheSecond(): void
    {
        $member = $this->createTestUser();
        $this->grant($member, $this->library);
        $second = $this->book($this->library, new BookFacts(title: 'Salt Road Part Two'), ['Salt Road B/01.mp3', 'Salt Road B/02.mp3']);
        $path = '/api/audiobooks/' . $this->id($this->book);
        self::assertSame(200, $this->authenticatedRequest('PUT', $path . '/finished', $member, ['finished' => true])->getStatusCode());

        $this->post($this->id($this->book) . '/join', ['audiobook' => $this->id($second)]);

        $book = $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member), 200, 'data')['data'];
        self::assertSame(['file' => $book['files'][3]['publicId'], 'offsetMs' => 0, 'timeMs' => 180_000], $book['listening']['position']);
        self::assertNull($book['listening']['finishedAt']);
    }

    public function testAPositionGoesWithItsFileWhenABookIsSplit(): void
    {
        $member = $this->createTestUser();
        $this->grant($member, $this->library);
        $files = array_column($this->read($this->id($this->book))['files'], 'publicId');
        $path = '/api/audiobooks/' . $this->id($this->book);
        self::assertSame(200, $this->authenticatedRequest('PUT', $path . '/position', $member, ['file' => $files[1], 'offsetMs' => 5000, 'observedAt' => '2026-12-28T10:00:00Z'])->getStatusCode());

        $split = $this->post($this->id($this->book) . '/split', ['files' => [$files[1], $files[2]]]);

        $books = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/continue-listening', $member), 200, 'data')['data'];
        self::assertSame([[$split['publicId'], 5000]], array_map(static fn (array $book): array => [$book['publicId'], $book['listening']['position']['timeMs']], $books));
    }

    public function testBooksOfTwoLibrariesAndABookWithItselfAreNotJoined(): void
    {
        $foreign = $this->book($this->library(), new BookFacts(title: 'Foreign'), ['Foreign/01.mp3']);

        foreach ([$this->book, $foreign] as $other) {
            self::assertSame(422, $this->authenticatedRequest('POST', self::ROOT . $this->id($this->book) . '/join', $this->administrator, ['audiobook' => $this->id($other)])->getStatusCode());
            self::assertSame(Command::INVALID, $this->console('app:audiobook:join', ['book' => $this->id($this->book), 'joined' => $this->id($other), '--force' => true])->getStatusCode());
        }
        self::assertNotNull($this->audiobooks()->find($foreign->getId()));
    }

    public function testSplittingMakesABookOfTheChosenFiles(): void
    {
        $files = array_column($this->read($this->id($this->book))['files'], 'publicId');

        $split = $this->post($this->id($this->book) . '/split', ['files' => [$files[1], $files[2]]]);

        self::assertNotSame($this->id($this->book), $split['publicId']);
        self::assertSame(['Salt Road', ['Salt Road/02.mp3', 'Salt Road/03.mp3'], [1, 2]], [$split['title'], array_column($split['files'], 'path'), array_column($split['files'], 'position')]);
        self::assertSame(['Salt Road/01.mp3'], array_column($this->read($this->id($this->book))['files'], 'path'));
        self::assertSame(409, $this->authenticatedRequest('POST', self::ROOT . $this->id($this->book) . '/split', $this->administrator, ['files' => [$files[0]]])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('POST', self::ROOT . $this->id($this->book) . '/split', $this->administrator, ['files' => [$files[1]]])->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('POST', self::ROOT . $this->id($this->book) . '/split', $this->administrator, ['files' => []])->getStatusCode());
        self::assertSame(['Salt Road/02.mp3'], array_column($this->json('app:audiobook:split', ['book' => $split['publicId'], 'files' => [$files[1]]])['files'], 'path'));
    }

    public function testChoosingACover(): void
    {
        $picture = $this->picture();

        $answer = $this->upload($picture);
        self::assertSame(200, $answer[0], json_encode($answer[1], JSON_THROW_ON_ERROR));
        self::assertSame(['cover'], $answer[1]['data']['corrected']);
        $first = $answer[1]['data']['coverUrl'];
        self::assertNotNull($first);

        $second = $this->json('app:audiobook:cover:set', ['book' => $this->id($this->book), 'path' => $picture]);
        self::assertNotSame($first, $second['coverUrl']);
        self::assertSame(1, $this->connection()->fetchOne("SELECT count(*) FROM images WHERE imageable_type = 'audiobook'"), 'The replaced cover is gone.');

        file_put_contents($picture, 'no picture');
        self::assertSame(422, $this->upload($picture)[0]);
        self::assertSame(Command::INVALID, $this->console('app:audiobook:cover:set', ['book' => $this->id($this->book), 'path' => '/nowhere.jpg'])->getStatusCode());
    }

    public function testTheReviewListNamesWhatCannotBePlayedAndBooksWithoutAnAuthor(): void
    {
        $this->file($this->book, $this->library, 'Salt Road/04.mp3', null, AudioCondition::Damaged);
        $nameless = $this->book($this->library, new BookFacts(title: 'Winter Letters'), ['Winter Letters.m4b', 'Winter Letters 2.m4b']);
        $this->book($this->library, new BookFacts(title: 'Gone'), ['Gone.m4b'], available: false);

        $reviews = $this->read('review?limit=100');

        self::assertSame(
            [['Salt Road', 'Salt Road/04.mp3', 'damaged'], ['Winter Letters', 'Winter Letters 2.m4b', 'no_author']],
            array_map(static fn (array $review): array => [$review['audiobook']['title'], $review['path'], $review['reason']], $reviews),
        );
        self::assertSame($reviews, $this->json('app:audiobook:review', []));
        $this->json('app:audiobook:correct', ['book' => $this->id($nameless), '--author' => ['']]);
        self::assertSame(['damaged'], array_column($this->read('review'), 'reason'), 'An administrator confirmed that the book has no author.');
    }

    public function testTheConsoleListsBooksAndShowsOne(): void
    {
        $this->book($this->library, new BookFacts(title: 'Winter Letters', authors: ['Ove Sprogøe'], narrators: ['Kirsten Walther']), ['Winter Letters.m4b']);
        $this->book($this->library, new BookFacts(title: 'Gone'), ['Gone.m4b'], available: false);
        $library = $this->library->getPublicId()->toString();

        self::assertSame(['Salt Road', 'Winter Letters'], array_column($this->json('app:audiobook:list', ['--library' => $library]), 'title'));
        self::assertSame(['Winter Letters'], array_column($this->json('app:audiobook:list', ['--query' => 'walther WINTER']), 'title'));
        self::assertSame([], $this->json('app:audiobook:list', ['--query' => '100%']));
        self::assertSame($this->read($this->id($this->book)), $this->json('app:audiobook:list', ['--book' => $this->id($this->book)]));
        self::assertStringContainsString('0:03:00', $this->console('app:audiobook:list', ['--book' => $this->id($this->book)])->getDisplay());
        self::assertSame(Command::FAILURE, $this->console('app:audiobook:list', ['--book' => str_repeat('a', 21)])->getStatusCode());
        self::assertSame(Command::INVALID, $this->console('app:audiobook:list', ['--limit' => '101'])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::ROOT . $this->id($this->book), $this->administrator, $body), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', self::ROOT . $path, $this->administrator, $body), 200, 'data')['data'];
    }

    /** @return array<array-key, mixed> */
    private function read(string $path): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOT . $path, $this->administrator), 200, 'data')['data'];
    }

    private function raw(string $method, string $path, string $body): int
    {
        $this->client->request($method, self::ROOT . $path, server: [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $this->administrator->getId()->toString(),
        ], content: $body);

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array{int, array<string, mixed>} */
    private function upload(string $picture): array
    {
        $this->client->request(
            'POST',
            self::ROOT . $this->id($this->book) . '/cover',
            files: ['cover' => new UploadedFile($picture, 'cover.png', 'image/png', test: true)],
            server: [BaanderHeader::TestUserId->serverKey() => $this->administrator->getId()->toString()],
        );
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function picture(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cover');
        $image = imagecreatetruecolor(20, 20);
        imagepng($image, $path);

        return $path;
    }

    private function id(Audiobook $book): string
    {
        return $book->getPublicId()->toString();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<array-key, mixed>
     */
    private function json(string $command, array $input): array
    {
        $tester = $this->console($command, $input + ['--json' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());

        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $input */
    private function console(string $command, array $input): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find($command));
        $tester->execute($input, ['interactive' => false, 'capture_stderr_separately' => true]);

        return $tester;
    }
}
