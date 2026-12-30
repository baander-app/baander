<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Shared\Application\Http\BaanderHeader;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PodcastCorrectionTest extends TestCase
{
    use BuildsPodcastLibrary;

    private const string ROOT = '/api/admin/podcasts/';

    private User $administrator;
    private Library $library;
    private PodcastShow $show;
    private PodcastEpisode $episode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = $this->createAdminUser();
        $this->library = $this->podcastLibrary();
        $this->show = $this->show($this->library, 'Harbour Talk', author: 'Bodil Kjer');
        $this->episode = $this->episode($this->show, 'The Old Pier', '2026-03-01', 1, 3);
    }

    public function testMembersCannotCorrectAnything(): void
    {
        $member = $this->createTestUser();
        foreach ([
            ['GET', $this->ofShow()], ['PATCH', $this->ofShow()], ['POST', $this->ofShow() . '/cover'], ['GET', $this->ofShow() . '/episodes'],
            ['GET', $this->ofEpisode()], ['PATCH', $this->ofEpisode()], ['GET', 'review'],
        ] as [$method, $path]) {
            self::assertSame(403, $this->authenticatedRequest($method, self::ROOT . $path, $member, $method === 'GET' ? [] : ['title' => 'Mine'])->getStatusCode(), "$method $path");
        }
    }

    public function testCorrectingChangesTheGivenFieldsAndLocksThem(): void
    {
        $show = $this->patch($this->ofShow(), ['title' => ' Havnesnak ', 'author' => null]);
        self::assertSame(['Havnesnak', null, 'About Harbour Talk.', ['title', 'author']], [$show['title'], $show['author'], $show['description'], $show['corrected']]);
        self::assertSame(['https://baander.app/feeds/private-key', 'Harbour Talk'], [$show['feedUrl'], $show['folder']]);
        self::assertSame(['Havnesnak'], array_column($this->json('app:podcast:list', ['--query' => 'havnesnak']), 'title'));

        $episode = $this->patch($this->ofEpisode(), ['date' => '2024-02-29', 'number' => null]);
        self::assertSame(['2024-02-29', 'corrected', 1, null, ['date', 'number']], [$episode['publishedOn'], $episode['dateSource'], $episode['season'], $episode['number'], $episode['corrected']]);
        self::assertSame(['guid The Old Pier', 'Harbour Talk/The Old Pier.mp3', 'readable', true], [$episode['guid'], $episode['path'], $episode['condition'], $episode['available']]);

        $episode = $this->json('app:podcast:episode:correct', ['episode' => $this->id($this->episode), '--title' => 'The New Pier', '--season' => '', '--number' => '12']);
        self::assertSame(['The New Pier', null, 12, ['title', 'date', 'season', 'number']], [$episode['title'], $episode['season'], $episode['number'], $episode['corrected']]);
        $show = $this->json('app:podcast:show:correct', ['show' => $this->id($this->show), '--description' => 'Boats.']);
        self::assertSame(['Boats.', ['title', 'author', 'description']], [$show['description'], $show['corrected']]);
    }

    public function testACorrectedDayMakesAShowOrderedByItsDays(): void
    {
        $unknown = $this->episode($this->show, 'Unknown', '2026-12-28', 1, 1, source: DateSource::File);
        $titles = fn (): array => array_column($this->read($this->ofShow() . '/episodes'), 'title');
        $byNumber = $titles();

        $this->patch('episodes/' . $this->id($unknown), ['date' => '2026-03-08']);

        self::assertSame([['The Old Pier', 'Unknown'], ['Unknown', 'The Old Pier']], [$byNumber, $titles()]);
    }

    public function testImpossibleCorrectionsAreRefused(): void
    {
        foreach ([['title' => ' '], ['title' => null], ['title' => str_repeat('a', 501)], ['description' => str_repeat('a', 20_001)], ['author' => ['x']]] as $wrong) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', self::ROOT . $this->ofShow(), $this->administrator, $wrong)->getStatusCode(), json_encode($wrong, JSON_THROW_ON_ERROR));
        }
        foreach ([['title' => ''], ['date' => '2026-02-30'], ['date' => '2026'], ['date' => null], ['number' => -1], ['season' => 100_000]] as $wrong) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', self::ROOT . $this->ofEpisode(), $this->administrator, $wrong)->getStatusCode(), json_encode($wrong, JSON_THROW_ON_ERROR));
        }
        $unknown = str_repeat('a', 21);
        self::assertSame(404, $this->authenticatedRequest('GET', self::ROOT . "shows/{$unknown}/episodes", $this->administrator)->getStatusCode());
        foreach (["shows/{$unknown}", "episodes/{$unknown}"] as $path) {
            self::assertSame(404, $this->authenticatedRequest('GET', self::ROOT . $path, $this->administrator)->getStatusCode());
            self::assertSame(404, $this->authenticatedRequest('PATCH', self::ROOT . $path, $this->administrator, ['title' => 'x'])->getStatusCode());
        }
        foreach ([[], ['--date' => 'soon']] as $wrong) {
            self::assertSame(Command::INVALID, $this->console('app:podcast:episode:correct', ['episode' => $this->id($this->episode)] + $wrong)->getStatusCode());
        }
        self::assertSame(Command::INVALID, $this->console('app:podcast:show:correct', ['show' => $this->id($this->show)])->getStatusCode());
        self::assertSame(Command::FAILURE, $this->console('app:podcast:list', ['--show' => $unknown])->getStatusCode());
    }

    public function testChoosingACover(): void
    {
        $picture = (string) tempnam(sys_get_temp_dir(), 'cover');
        imagepng(imagecreatetruecolor(20, 20), $picture);

        $this->client->request(
            'POST',
            self::ROOT . $this->ofShow() . '/cover',
            files: ['cover' => new UploadedFile($picture, 'cover.png', 'image/png', test: true)],
            server: [BaanderHeader::TestUserId->serverKey() => $this->administrator->getId()->toString()],
        );
        $first = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(['cover'], $first['corrected']);
        self::assertNotNull($first['coverUrl']);
        self::assertSame($first['coverUrl'], $this->read($this->ofEpisode())['coverUrl'], 'An episode without a picture shows that of its show.');

        $second = $this->json('app:podcast:cover:set', ['show' => $this->id($this->show), 'path' => $picture]);
        self::assertNotSame($first['coverUrl'], $second['coverUrl']);
        self::assertSame(1, $this->connection()->fetchOne("SELECT count(*) FROM images WHERE imageable_type = 'podcast'"), 'The replaced cover is gone.');
        self::assertSame(Command::INVALID, $this->console('app:podcast:cover:set', ['show' => $this->id($this->show), 'path' => '/nowhere.jpg'])->getStatusCode());
    }

    public function testTheReviewListNamesWhatCannotBePlayedAndDatesThatOnlyTheFileTells(): void
    {
        $this->episode($this->show, 'Damaged', '2026-03-08', condition: AudioCondition::Damaged);
        $this->episode($this->show, 'Uncertain', '2026-12-28', source: DateSource::File);
        $this->episode($this->show, 'Gone', '2026-12-28', available: false, source: DateSource::File);

        $reviews = $this->read('review');

        self::assertSame(
            [['Damaged', 'damaged', 'tag'], ['Uncertain', 'uncertain_date', 'file']],
            array_map(static fn (array $review): array => [$review['episode']['title'], $review['reason'], $review['episode']['dateSource']], $reviews),
        );
        self::assertSame($reviews, $this->json('app:podcast:review', []));
        self::assertStringContainsString('time of the file', $this->console('app:podcast:review', [])->getDisplay());
        $this->json('app:podcast:episode:correct', ['episode' => $reviews[1]['episode']['publicId'], '--date' => '2026-03-15']);
        self::assertSame(['damaged'], array_column($this->read('review'), 'reason'));
    }

    public function testTheConsoleListsShowsAndEpisodes(): void
    {
        $this->episode($this->show, 'Gone', '2026-03-08', available: false);
        $this->show($this->library, 'Sea Notes', ['2026-02-01']);

        self::assertSame([['Harbour Talk', 1], ['Sea Notes', 1]], array_map(static fn (array $show): array => [$show['title'], $show['episodeCount']], $this->json('app:podcast:list', [])));
        self::assertSame(['Sea Notes'], array_column($this->json('app:podcast:list', ['--query' => 'sea', '--library' => $this->library->getPublicId()->toString()]), 'title'));
        self::assertSame($this->read($this->ofShow() . '/episodes'), $this->json('app:podcast:list', ['--show' => $this->id($this->show)]));
        self::assertSame(['Gone', 'The Old Pier'], array_column($this->read($this->ofShow() . '/episodes'), 'title'));
        self::assertSame($this->read($this->ofEpisode()), $this->json('app:podcast:list', ['--episode' => $this->id($this->episode)]));
        self::assertStringContainsString('1:00:00', $this->console('app:podcast:list', ['--episode' => $this->id($this->episode)])->getDisplay());
    }

    private function ofShow(): string
    {
        return 'shows/' . $this->id($this->show);
    }

    private function ofEpisode(): string
    {
        return 'episodes/' . $this->id($this->episode);
    }

    private function id(PodcastShow|PodcastEpisode $item): string
    {
        return $item->getPublicId()->toString();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $path, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::ROOT . $path, $this->administrator, $body), 200, 'data')['data'];
    }

    /** @return array<array-key, mixed> */
    private function read(string $path): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOT . $path, $this->administrator), 200, 'data')['data'];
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
