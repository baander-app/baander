<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Tests\Functional\TestCase;
use App\Tests\Integration\SpokenAudio\ScansSpokenAudio;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;

/** What members read of the texts in files, from the scan to the answer. */
final class ImportedTextTest extends TestCase
{
    use ScansSpokenAudio;

    private const string FEED = 'https://feeds.baander.app/harbour?key=SECRET&show=1';

    private User $member;

    protected function tearDown(): void
    {
        $this->removeFolders();
        parent::tearDown();
    }

    /**
     * Download programs write the address of the page into the comment, and sometimes that is the feed's.
     *
     * @param array<string, string> $tags
     */
    #[TestWith([['feed' => self::FEED, 'comment' => self::FEED], null])]
    #[TestWith([['comment' => self::FEED], null])]
    #[TestWith([['comment' => 'www.baander.app/pier https://baander.app/boats'], null])]
    #[TestWith([['feed' => self::FEED, 'description' => self::FEED, 'comment' => 'We walk out.'], 'We walk out.'])]
    #[TestWith([['feed' => self::FEED, 'description' => 'We walk out. Subscribe: feed:' . self::FEED . '/ today'], 'We walk out. Subscribe:  today'])]
    #[TestWith([['feed' => self::FEED, 'description' => 'At feeds.baander.app/harbour?key=SECRET&amp;show=1'], 'At'])]
    #[TestWith([['feed' => 'harbour', 'description' => 'At the harbour.'], 'At the harbour.'])]
    #[TestWith([['description' => 'More at https://baander.app/pier.'], 'More at https://baander.app/pier.'])]
    public function testTheAddressOfAPaidFeedReachesNoMember(array $tags, ?string $expected): void
    {
        $this->libraryOf(LibraryType::Podcast);
        $this->mp3('Harbour/Pier.mp3', 'a', ['title' => 'Pier', ...$tags], chapters: ['Pier ' . ($tags['feed'] ?? '')]);
        $this->mp3('Harbour/Boats.mp3', 'b', ['title' => 'Boats']);
        $this->scanAndImport();

        [$pier] = $this->read('/api/podcasts/episodes?q=pier');
        $detail = $this->read('/api/podcasts/episodes/' . $pier['publicId']);

        self::assertSame($expected, $detail['description']);
        self::assertStringNotContainsString('SECRET', json_encode([$detail, $this->read('/api/podcasts/shows/' . $pier['show']['publicId'])], JSON_THROW_ON_ERROR));
    }

    public function testTheAddressIsTakenOutOfTheFilesBesideTheEpisodesToo(): void
    {
        $this->libraryOf(LibraryType::Podcast);
        $this->mp3('Harbour/Pier.mp3', 'a', ['feed' => self::FEED]);
        $this->file('Harbour/Pier.info.json', json_encode(['title' => 'Pier ' . self::FEED, 'description' => 'We walk out. ' . self::FEED], JSON_THROW_ON_ERROR));
        $this->file('Harbour/podcast.nfo', '<podcast><title>Harbour</title><plot>Of ' . htmlspecialchars(self::FEED) . '</plot></podcast>');
        $this->scanAndImport();

        [$pier] = $this->read('/api/podcasts/episodes');
        self::assertSame('Pier', $pier['title']);
        self::assertSame('We walk out.', $this->read('/api/podcasts/episodes/' . $pier['publicId'])['description']);
        self::assertSame('Of', $this->read('/api/podcasts/shows/' . $pier['show']['publicId'])['description']);
    }

    public function testDescriptionsInHtmlArePlainText(): void
    {
        $html = '<p>We walk out on the <a href="https://baander.app/pier">pier</a> &amp; back.</p><p>Then home.</p>';
        $this->libraryOf(LibraryType::Podcast);
        $this->mp3('Harbour/Pier.mp3', 'a', ['description' => $html]);
        $this->mp3('Harbour/Boats.mp3', 'b', ['title' => 'Boats', 'comment' => $html]);
        $this->mp3('Harbour/Signs.mp3', 'c', ['title' => 'Signs', 'description' => 'When 3 < 4 and <Bodil Kjer> speaks.']);
        $this->scanAndImport();

        $descriptions = array_map(
            fn (array $episode): ?string => $this->read('/api/podcasts/episodes/' . $episode['publicId'])['description'],
            array_column($this->read('/api/podcasts/episodes'), null, 'title'),
        );
        ksort($descriptions);

        self::assertSame(
            ['Boats' => "We walk out on the pier & back.\nThen home.", 'Pier' => "We walk out on the pier & back.\nThen home.", 'Signs' => 'When 3 < 4 and <Bodil Kjer> speaks.'],
            $descriptions,
        );
    }

    public function testTheSameHoldsForBooks(): void
    {
        $this->libraryOf(LibraryType::Audiobook);
        $this->mp3('Pier.mp3', 'a', ['album' => 'Pier', 'feed' => self::FEED, 'description' => self::FEED]);
        $this->mp3('Boats.mp3', 'b', ['album' => 'Boats', 'description' => '<p>Of <b>boats</b>.</p>']);
        $this->mp3('Salt Road/1.mp3', 'c', ['album' => 'Salt Road', 'feed' => self::FEED]);
        $this->file('Salt Road/metadata.json', json_encode(['description' => 'Of salt. ' . self::FEED], JSON_THROW_ON_ERROR));
        $this->scanAndImport();

        $descriptions = array_map(
            fn (array $book): ?string => $this->read('/api/audiobooks/' . $book['publicId'])['description'],
            array_column($this->read('/api/audiobooks'), null, 'title'),
        );

        self::assertSame(['Boats' => 'Of boats.', 'Pier' => null, 'Salt Road' => 'Of salt.'], $descriptions);
    }

    /** An error page that was saved as an episode has no tags, so the time of the file is its date. */
    public function testAFileThatDoesNotPlayLeavesTheOrderOfItsShowAlone(): void
    {
        $this->libraryOf(LibraryType::Podcast);
        // The feed counted from 1 again.
        foreach (['Pier' => ['2026-01-01', 1], 'Boats' => ['2026-01-08', 2], 'Tides' => ['2026-02-01', 1], 'Ropes' => ['2026-02-08', 2]] as $title => [$day, $track]) {
            $this->mp3("Harbour/{$title}.mp3", $title, ['title' => $title, 'track' => $track, 'released' => $day]);
        }
        $this->scanAndImport();
        $byDate = ['Ropes', 'Tides', 'Boats', 'Pier'];
        self::assertSame($byDate, $this->order());

        $this->file('Harbour/Error.mp3', '<html><body>Not found</body></html>');
        $this->scanAndImport();
        self::assertSame($byDate, $this->order());

        $this->mp3('Harbour/Undated.mp3', 'x', ['title' => 'Undated']);
        $this->scanAndImport();
        self::assertSame(['Ropes', 'Boats', 'Tides', 'Pier', 'Undated'], $this->order());

        new Filesystem()->remove($this->root . '/Harbour/Undated.mp3');
        self::assertSame([], $this->scan(), 'A file that is gone is published to nobody.');
        self::assertSame($byDate, $this->order());
    }

    private function libraryOf(LibraryType $type): void
    {
        $this->member = $this->createTestUser();
        $this->scanFolderOf($type);
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->member->getId(), $this->library->getId());
    }

    /** @return list<string> the titles of the only show in the member's order */
    private function order(): array
    {
        [$show] = $this->read('/api/podcasts/shows');

        return array_column($this->read('/api/podcasts/shows/' . $show['publicId'] . '/episodes'), 'title');
    }

    /** @return array<array-key, mixed> */
    private function read(string $path): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $this->member), 200, 'data')['data'];
    }
}
