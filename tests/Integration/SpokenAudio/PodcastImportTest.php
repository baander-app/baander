<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\CorrectShowCommand;
use App\SpokenAudio\Application\Command\ShowChange;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PodcastImportTest extends KernelTestCase
{
    use ScansSpokenAudio;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scanFolderOf(LibraryType::Podcast);
    }

    protected function tearDown(): void
    {
        $this->removeFolders();
        parent::tearDown();
    }

    public function testAFolderIsAShowWithTheEpisodesOfItsSeasonsAndNothingOfItIsMusic(): void
    {
        $show = ['album' => 'Harbour Talk', 'artist' => 'Bodil Kjer', 'feed' => 'https://baander.app/feeds/harbour'];
        $this->mp3('Harbour/Trailer.mp3', 'trailer', [...$show, 'title' => 'Trailer', 'released' => '2025-12-24']);
        $this->mp3('Harbour/Season 1/01.mp3', 'one', [...$show, 'title' => 'The Old Pier', 'released' => '2026-01-07', 'guid' => 'harbour-1', 'description' => 'How it was built.']);
        // One episode was released as part of another podcast too.
        $this->mp3('Harbour/Season 2/01.mp3', 'two', ['album' => 'Sea Notes', 'title' => 'The New Pier', 'released' => '2026-02-04']);

        self::assertCount(1, $this->scanAndImport());

        self::assertSame([['Harbour Talk', 'Bodil Kjer', 'https://baander.app/feeds/harbour', 'Harbour']], $this->shows());
        self::assertSame(
            [
                ['Trailer', '2025-12-24', 'tag', null, null, null, null],
                ['The Old Pier', '2026-01-07', 'tag', 1, 1, 'How it was built.', 'harbour-1'],
                ['The New Pier', '2026-02-04', 'tag', 2, 1, null, null],
            ],
            $this->episodes('title, published_on, date_source, season, number, description, guid'),
        );
        foreach (['albums', 'artists', 'genres', 'songs'] as $table) {
            self::assertSame(0, $this->connection()->fetchOne("SELECT count(*) FROM {$table}"), "The import adds nothing to {$table}.");
        }
    }

    public function testDatesOfTagsSidecarsAndNamesSortTogetherAndThatOfAFileIsMarked(): void
    {
        $this->mp3('Harbour/Rfc.mp3', 'a', ['released' => 'Sun, 01 Mar 2026 06:00:00 +0200']);
        $this->mp3('Harbour/Iso.mp3', 'b', ['released' => '2026-02-20T10:00:00Z']);
        $this->mp3('Harbour/2026-02-25 - Named.mp3', 'c');
        $this->mp3('Harbour/Saved.mp3', 'd');
        $this->file('Harbour/Saved.info.json', (string) json_encode(['title' => 'Saved', 'upload_date' => '20260227']));
        $this->mp3('Harbour/Compact.mp3', 'e', ['released' => '20260222']);
        $this->mp3('Harbour/Year.mp3', 'f', ['date' => '2026']);
        $this->mp3('Harbour/Unknown.mp3', 'g');
        touch($this->root . '/Harbour/Unknown.mp3', (int) strtotime('2026-02-23T12:00:00Z'));

        $this->scanAndImport();

        self::assertSame(
            [
                ['Year', '2026-01-01', 'year'],
                ['Iso', '2026-02-20', 'tag'],
                ['Compact', '2026-02-22', 'tag'],
                ['Unknown', '2026-02-23', 'file'],
                ['Named', '2026-02-25', 'name'],
                ['Saved', '2026-02-27', 'sidecar'],
                ['Rfc', '2026-03-01', 'tag'],
            ],
            $this->episodes('title, published_on, date_source'),
        );
    }

    public function testTheTimeOfAFileThatNothingElseDatesStaysWhenItsTagsChange(): void
    {
        $this->mp3('Harbour/Unknown.mp3', 'a');
        touch($this->root . '/Harbour/Unknown.mp3', (int) strtotime('2026-02-23T12:00:00Z'));
        $this->scanAndImport();

        $this->mp3('Harbour/Unknown.mp3', 'a', ['title' => 'The Old Pier']);
        $this->scanAndImport();

        self::assertSame([['The Old Pier', '2026-02-23', 'file']], $this->episodes('title, published_on, date_source'));
    }

    public function testFilesBesideAnEpisodeAndInTheFolderDescribeThemAlsoWhenTheyArriveLater(): void
    {
        $this->mp3('Harbour/one.mp3', 'one', ['album' => 'harbour_talk']);
        $this->mp3('Harbour/two.mp3', 'two', ['album' => 'harbour_talk']);
        $this->scanAndImport();
        self::assertSame(['one', 'two'], array_column($this->episodes('title', 'sort_key'), 0));

        $this->file('Harbour/tvshow.nfo', '<tvshow><title>Harbour Talk</title><studio>Coast Radio</studio><plot>Boats.</plot></tvshow>');
        $this->file('Harbour/one.info.json', "\xEF\xBB\xBF" . json_encode(['title' => 'The Old Pier', 'timestamp' => 1772323200, 'season_number' => 3, 'episode_number' => 4, 'description' => '<p>First.</p><p>Then.</p>', 'id' => 'h-1']));
        // Without a declaration, and in the encoding of Windows.
        $this->file('Harbour/two.nfo', iconv('UTF-8', 'Windows-1252', '<episodedetails><title>Bådehavnen</title><aired>2026-03-08</aired><season>-1</season><plot>Både.</plot></episodedetails>') ?: '');
        $this->file('Harbour/._two.nfo', "\0\5\x16\7");
        $this->scanAndImport();

        self::assertSame([['Harbour Talk', 'Coast Radio', null, 'Harbour']], $this->shows());
        self::assertSame(
            [['The Old Pier', '2026-03-01', 'sidecar', 3, 4, "First.\nThen.", 'h-1'], ['Bådehavnen', '2026-03-08', 'sidecar', null, null, 'Både.', null]],
            $this->episodes('title, published_on, date_source, season, number, description, guid'),
        );
    }

    /**
     * @param array<string, string> $files    the audio by path
     * @param list<string>          $expected the titles of the shows
     */
    #[DataProvider('foldersNamedByNumbers')]
    public function testAFolderThatIsNamedByANumberAloneIsAShowInTheLibraryAndASeasonBelowOne(array $files, array $expected): void
    {
        foreach ($files as $name => $audio) {
            $this->mp3($name, $audio);
        }

        $this->scanAndImport();

        self::assertSame($expected, array_column($this->shows(), 0));
        self::assertCount(count($files), $this->episodes('title'));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function foldersNamedByNumbers(): iterable
    {
        yield 'a show named by a year' => [['1984/The Old Pier.mp3' => 'a'], ['1984']];
        yield 'a show named by a short number' => [['5/The Old Pier.mp3' => 'a'], ['5']];
        yield 'a folder for each year' => [['Harbour/2025/Pier.mp3' => 'a', 'Harbour/2026/Boats.mp3' => 'b'], ['Harbour']];
    }

    public function testLooseFilesAreTheEpisodesOfAShowWithTheNameOfTheLibrarysFolder(): void
    {
        $this->mp3('The Old Pier.mp3', 'a');

        $this->scanAndImport();

        self::assertSame([[basename($this->root), null, null, '']], $this->shows());
    }

    public function testAScanOfUnchangedFilesWritesNothing(): void
    {
        $this->mp3('Harbour/01.mp3', 'a', ['album' => 'Harbour Talk'], picture: self::picture());
        $this->mp3('Harbour/02.mp3', 'b', ['album' => 'Harbour Talk']);
        $this->file('Harbour/02.info.json', '{"title": "Boats", "upload_date": "20260301"}');
        $this->file('Harbour/02.jpg', self::picture(90));
        $this->scanAndImport();
        $before = $this->rows();

        self::assertSame([], $this->scan());
        $this->scanAndImport(rescan: true);

        self::assertSame($before, $this->rows());
    }

    public function testARenamedFolderKeepsTheShowAndItsEpisodesAlsoWhenTheyWereRetagged(): void
    {
        $this->mp3('Other/01.mp3', 'other');
        foreach ([1, 2, 3] as $number) {
            $this->mp3("Harbor/0{$number}.mp3", "part {$number}", ['title' => "Part {$number}"]);
        }
        $this->scanAndImport();
        $before = $this->ids();

        new Filesystem()->remove($this->root . '/Harbor');
        foreach ([1, 2, 3] as $number) {
            $this->mp3("Harbour Talk/Season 1/Episode {$number}.mp3", "part {$number}", ['title' => "Pier {$number}", 'album' => 'Harbour Talk']);
        }
        $this->scanAndImport();

        self::assertSame($before, $this->ids());
        self::assertSame(['Harbour Talk', 'Other'], array_column($this->shows(), 0));
    }

    /** The first message of a folder holds a part of its episodes only. */
    public function testARenamedFolderWithMoreEpisodesThanAMessageHoldsStaysOneShow(): void
    {
        $this->mp3('Other/01.mp3', 'other');
        for ($number = 1; $number <= 130; $number++) {
            $this->mp3("Harbor/{$number}.mp3", "part {$number}", milliseconds: 240);
        }
        self::assertCount(3, $this->scanAndImport());
        $before = $this->ids();
        self::assertCount(131, $before);

        new Filesystem()->rename($this->root . '/Harbor', $this->root . '/Harbour');
        $this->scanAndImportAtOnce();

        self::assertSame($before, $this->ids());
    }

    public function testShowsThatSwapTheirFoldersStayWhatTheyAreAlsoWhenTheImportFollowsTheScanClosely(): void
    {
        foreach (['Harbour' => 'a', 'Sea' => 'b', 'Tower' => 'c'] as $folder => $audio) {
            $this->mp3("{$folder}/1.mp3", "{$audio}1");
            $this->mp3("{$folder}/2.mp3", "{$audio}2");
        }
        $this->scanAndImport();
        $before = $this->ids();

        foreach (['Harbour' => 'x', 'Sea' => 'Harbour', 'Tower' => 'Sea', 'x' => 'Tower'] as $from => $to) {
            new Filesystem()->rename("{$this->root}/{$from}", "{$this->root}/{$to}");
        }
        $this->scanAndImportAtOnce();

        self::assertSame($before, $this->ids());
        self::assertSame(['Harbour', 'Sea', 'Tower'], array_column($this->shows(), 3));
    }

    public function testFilesWhoseNamesWereSwappedStayWhatTheyAre(): void
    {
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Harbour/2.mp3', 'b');
        $this->scanAndImport();
        $before = $this->ids();

        foreach (['1' => 'x', '2' => '1', 'x' => '2'] as $from => $to) {
            new Filesystem()->rename("{$this->root}/Harbour/{$from}.mp3", "{$this->root}/Harbour/{$to}.mp3");
        }
        $this->scanAndImport();

        self::assertSame($before, $this->ids());
    }

    public function testAnotherEpisodeUnderAKnownNameIsNewAndABetterRecordingIsNot(): void
    {
        $this->mp3('Harbour/latest.mp3', 'a', ['title' => 'The Old Pier', 'guid' => 'h-1']);
        $this->mp3('Harbour/pilot.mp3', 'b', ['title' => 'Pilot']);
        $this->scanAndImport();
        [$pier, $pilot] = [$this->idOf('The Old Pier'), $this->idOf('Pilot')];

        $this->mp3('Harbour/latest.mp3', 'c', ['title' => 'The Old Pier', 'guid' => 'h-2']);
        $this->mp3('Harbour/pilot.mp3', 'd', ['title' => 'pilot']);
        $this->scanAndImport();

        self::assertSame($pilot, $this->idOf('pilot'));
        self::assertSame(
            [[null, 'h-1', $pier], ['Harbour/latest.mp3', 'h-2', $this->connection()->fetchOne("SELECT id FROM podcast_episodes WHERE guid = 'h-2'")]],
            $this->connection()->fetchAllNumeric("SELECT substring(path FROM 'Harbour/.*'), guid, id FROM podcast_episodes WHERE title = 'The Old Pier' ORDER BY guid"),
        );
    }

    public function testACopiedFolderIsAnotherShowAndLeavesTheFirstAlone(): void
    {
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Harbour/2.mp3', 'b');
        $this->scanAndImport();
        $before = $this->ids();

        new Filesystem()->mirror($this->root . '/Harbour', $this->root . '/Backup');
        $this->scanAndImport();

        self::assertCount(4, $this->ids());
        self::assertSame($before, array_intersect_key($this->ids(), $before));
        self::assertSame(['Backup', 'Harbour'], array_column($this->shows(), 0));
    }

    public function testEpisodesThatMoveIntoAnotherShowEmptyTheirOwn(): void
    {
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Sea/1.mp3', 'b');
        $this->scanAndImport();
        $episodes = array_column($this->ids(), 0);

        new Filesystem()->rename($this->root . '/Sea/1.mp3', $this->root . '/Harbour/2.mp3');
        new Filesystem()->remove($this->root . '/Sea');
        $this->scanAndImport();

        self::assertSame($episodes, array_column($this->ids(), 0));
        self::assertSame(['Harbour'], array_column($this->shows(), 0));
    }

    public function testAnEpisodeWhoseFileWentAndCameBackIsTheSame(): void
    {
        $this->mp3('Other/01.mp3', 'other');
        $this->mp3('Harbour/1.mp3', 'a', ['album' => 'Harbour Talk']);
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->rename($this->root . '/Harbour', $this->root . '.away');
        $this->scanAndImport();
        self::assertSame($before['episodes'], $this->rows()['episodes']);
        new Filesystem()->rename($this->root . '.away', $this->root . '/Harbour');
        $this->scanAndImport();

        self::assertSame($before['shows'], $this->rows()['shows']);
    }

    public function testEpisodesThatAreGoneNoLongerNameTheShow(): void
    {
        $this->mp3('Other/01.mp3', 'other');
        foreach ([1, 2, 3] as $number) {
            $this->mp3("Harbour/{$number}.mp3", "a{$number}", ['album' => 'Harbour Talk']);
        }
        $this->scanAndImport();

        new Filesystem()->remove($this->root . '/Harbour');
        $this->mp3('Harbour/New.mp3', 'b', ['album' => 'Sea Notes']);
        $this->scanAndImport();

        self::assertSame(['Other', 'Sea Notes'], array_column($this->shows(), 0));
        self::assertCount(5, $this->episodes('title'));
    }

    /** A name can consist of spaces and underscores, which separate words in others. */
    public function testFilesAndFoldersWithoutALetterInTheirNamesAreImportedUnderTheirRawNames(): void
    {
        foreach (['_', '', ' ', "\u{3000}", 'Good'] as $name) {
            $this->mp3("Harbour/{$name}.mp3", "file {$name}");
        }
        $this->mp3('_/Pier.mp3', 'a');
        $this->mp3('Publisher/___/Pier.mp3', 'b', ['album' => 'Sea Notes']);
        $this->mp3(' /Pier.mp3', 'c');

        $this->scanAndImport();

        self::assertSame(['" "', 'Harbour', 'Sea Notes', '_'], array_column($this->shows(), 0));
        self::assertEqualsCanonicalizing(
            ['_.mp3', '.mp3', '.mp3', '.mp3', 'Good'],
            $this->column("SELECT title FROM podcast_episodes WHERE relative_path LIKE 'Harbour/%'"),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARenamedShowKeepsItsCorrectionsWhenAnotherOneTakesItsFolder(bool $newOneFirst): void
    {
        $this->mp3('Other/01.mp3', 'other');
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Harbour/2.mp3', 'b');
        $this->scanAndImport();
        $chosen = $this->correctAndChoose('Harbour');

        new Filesystem()->rename($this->root . '/Harbour', $this->root . '/Harbour Talk');
        $this->mp3('Harbour/New.mp3', 'c');
        $messages = array_column($this->scan(), null, 'directory');
        ksort($messages);
        self::assertSame([$this->root . '/Harbour', $this->root . '/Harbour Talk'], array_keys($messages));
        array_map($this->import(...), $newOneFirst ? $messages : array_reverse($messages));

        self::assertSame([['Corrected', 'Harbour Talk', $chosen], ['Harbour', 'Harbour', null], ['Other', 'Other', null]], $this->showsWithChoices());
        self::assertSame([$chosen, $chosen], $this->column("SELECT show_id FROM podcast_episodes WHERE relative_path LIKE 'Harbour Talk/%'"));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARenamedShowKeepsItsCorrectionsWhenItsFirstMessageHoldsNewEpisodesOnly(bool $newOnesFirst): void
    {
        $this->mp3('Other/01.mp3', 'other');
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Harbour/2.mp3', 'b');
        $this->scanAndImport();
        $chosen = $this->correctAndChoose('Harbour');

        new Filesystem()->rename($this->root . '/Harbour', $this->root . '/Harbour Talk');
        $this->mp3('Harbour Talk/Season 2/3.mp3', 'c');
        [$message] = $this->scan();
        $parts = [self::part($message, ['Harbour Talk/Season 2/3.mp3']), self::part($message, ['Harbour Talk/1.mp3', 'Harbour Talk/2.mp3'])];
        array_map($this->import(...), $newOnesFirst ? $parts : array_reverse($parts));

        self::assertSame([['Corrected', 'Harbour Talk', $chosen], ['Other', 'Other', null]], $this->showsWithChoices());
        self::assertCount(4, $this->episodes('title'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAShowGoesWithTheFolderThatGotMostOfItsEpisodes(bool $smallFolderFirst): void
    {
        $this->mp3('Other/01.mp3', 'other');
        foreach ([1, 2, 3] as $number) {
            $this->mp3("Harbour/{$number}.mp3", "a{$number}");
        }
        $this->scanAndImport();
        $chosen = $this->correctAndChoose('Harbour');

        foreach (['1' => 'Boats', '2' => 'Piers', '3' => 'Piers'] as $number => $folder) {
            new Filesystem()->mkdir("{$this->root}/{$folder}");
            new Filesystem()->rename("{$this->root}/Harbour/{$number}.mp3", "{$this->root}/{$folder}/{$number}.mp3");
        }
        new Filesystem()->remove($this->root . '/Harbour');
        $messages = array_column($this->scan(), null, 'directory');
        ksort($messages);
        array_map($this->import(...), $smallFolderFirst ? $messages : array_reverse($messages));

        self::assertSame([['Boats', 'Boats', null], ['Corrected', 'Piers', $chosen], ['Other', 'Other', null]], $this->showsWithChoices());
    }

    public function testAPictureThatCannotBeStoredHoldsUpNeitherTheOthersNorTheImport(): void
    {
        // The header of a picture can state any size.
        $impossible = "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('N2', 4_294_967_295, 1) . "\x08\x02\0\0\0" . pack('N', 0);
        foreach ([1, 2, 3] as $number) {
            $this->mp3("Harbour/{$number}.mp3", "a{$number}");
            $this->file("Harbour/{$number}.png", $number === 1 ? $impossible : self::picture(100 + $number));
        }
        $this->mp3('Harbour/4.mp3', 'a4', picture: self::picture(50));
        $this->file('Harbour/folder.jpg', self::picture(250));
        $reader = self::getContainer()->get(AudioFileReaderInterface::class);
        $failing = $this->createStub(AudioFileReaderInterface::class);
        $failing->method('read')->willReturnCallback($reader->read(...));
        $failing->method('picture')->willThrowException(new RuntimeException('The disk is full.'));
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(AudioFileReaderInterface::class, $failing);

        $this->scanAndImport();

        self::assertSame([[false, false], [true, true], [true, true], [true, false]], $this->episodes('cover_hash IS NOT NULL, cover_image_id IS NOT NULL', 'sort_key'));
        self::assertNotNull($this->connection()->fetchOne('SELECT cover_image_id FROM podcast_shows'));

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->mp3('Harbour/5.mp3', 'a5');
        $this->scanAndImport();
        self::assertSame([false, true, true, true, false], array_column($this->episodes('cover_image_id IS NOT NULL', 'sort_key'), 0), 'The next import tries it again.');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAKeptCopyOfAnEditedFileKeepsTheFormerChaptersAndPicture(bool $copyFirst): void
    {
        $this->mp3('Harbour/pier.mp3', 'a', picture: self::picture(100), chapters: ['Old one', 'Old two']);
        $this->scanAndImport();
        $before = $this->connection()->fetchOne('SELECT cover_hash FROM podcast_episodes');

        new Filesystem()->copy($this->root . '/Harbour/pier.mp3', $this->root . '/Harbour/original.mp3');
        $this->mp3('Harbour/pier.mp3', 'a', picture: self::picture(200), chapters: ['New one', 'New two', 'New three']);
        [$message] = $this->scan();
        $names = ['Harbour/pier.mp3', 'Harbour/original.mp3'];
        $this->import(self::part($message, $copyFirst ? array_reverse($names) : $names));

        self::assertSame(['Old one', 'Old two'], $this->chapterTitles('original'));
        self::assertSame(['New one', 'New two', 'New three'], $this->chapterTitles('pier'));
        $covers = $this->connection()->fetchAllKeyValue('SELECT title, cover_hash FROM podcast_episodes');
        self::assertSame($before, $covers['original']);
        self::assertNotSame($before, $covers['pier']);

        // The two have the same audio, so each path keeps its row and takes the contents of the other.
        new Filesystem()->rename($this->root . '/Harbour/pier.mp3', $this->root . '/x.mp3');
        new Filesystem()->rename($this->root . '/Harbour/original.mp3', $this->root . '/Harbour/pier.mp3');
        new Filesystem()->rename($this->root . '/x.mp3', $this->root . '/Harbour/original.mp3');
        $this->scanAndImport();
        self::assertSame([['New one', 'New two', 'New three'], ['Old one', 'Old two']], [$this->chapterTitles('original'), $this->chapterTitles('pier')]);
        self::assertSame($covers['pier'], $this->connection()->fetchOne("SELECT cover_hash FROM podcast_episodes WHERE title = 'original'"));
    }

    public function testTheEpisodesOfAShowShareOneImageOfTheirPictureAndTheFolderSetsThatOfTheShow(): void
    {
        $this->mp3('Harbour/1.mp3', 'a', picture: self::picture(100));
        $this->mp3('Harbour/2.mp3', 'b', picture: self::picture(100));
        $this->mp3('Harbour/3.mp3', 'c');
        $this->file('Harbour/3.png', self::picture(200));
        $this->scanAndImport();

        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM images'));
        [$one, $two, $three] = array_column($this->episodes('cover_image_id', 'sort_key'), 0);
        self::assertSame($one, $two);
        self::assertNotSame($one, $three);
        self::assertSame($one, $this->connection()->fetchOne('SELECT cover_image_id FROM podcast_shows'));

        $this->file('Harbour/folder.jpg', self::picture(250));
        $this->scanAndImport();
        self::assertNotContains($this->connection()->fetchOne('SELECT cover_image_id FROM podcast_shows'), [null, $one, $three]);
        self::assertSame(3, $this->connection()->fetchOne('SELECT count(*) FROM images'));

        foreach ([1, 2] as $number) {
            $this->mp3("Harbour/{$number}.mp3", $number === 1 ? 'a' : 'b');
        }
        $this->scanAndImport();
        self::assertSame([null, null, $three], array_column($this->episodes('cover_image_id', 'sort_key'), 0));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM images'));
    }

    public function testAFileThatCannotBePlayedIsKeptWithAReason(): void
    {
        $this->mp3('Harbour/1.mp3', 'a');
        $this->file('Harbour/2.mp3', self::picture());
        $this->scanAndImport();

        self::assertSame([['1', 'readable'], ['2', 'unsupported']], $this->episodes('title, condition', 'sort_key'));
    }

    public function testEndlessTextsAndImpossibleTimesAreCutSoThatTheEpisodesBesideThemAreImported(): void
    {
        $long = str_repeat('Endless title ', 80_000);
        $this->mp3('Harbour/1.mp3', 'a', ['title' => $long, 'album' => $long, 'artist' => $long, 'description' => $long, 'guid' => $long, 'released' => '9999-99-99', 'feed' => 'https://baander.app/' . $long]);
        $this->mp3('Harbour/2.mp3', 'b', ['title' => 'The Old Pier']);
        $this->file('Harbour/podcast.nfo', '<podcast><title>' . substr($long, 0, 100_000) . '</title></podcast>');
        $this->file('Harbour/2.info.json', (string) json_encode([
            'timestamp' => 1e300, 'episode_number' => 99_999_999_999, 'season_number' => -4, 'upload_date' => '20269999', 'description' => "Broken\0 text",
        ]));

        $this->scanAndImport();

        // The cut leaves a space at the end, which goes too.
        self::assertSame([[500, 500, 19_999, 500, 'file']], $this->connection()->fetchAllNumeric(
            'SELECT length(show.title), length(episode.title), length(episode.description), length(guid), date_source FROM podcast_episodes episode JOIN podcast_shows show ON show.id = episode.show_id WHERE episode.title LIKE \'Endless%\'',
        ));
        self::assertNull($this->connection()->fetchOne('SELECT feed_url FROM podcast_shows'));
        self::assertSame([['The Old Pier', null, 2, 'Broken text', 'file']], $this->connection()->fetchAllNumeric(
            'SELECT title, season, number, description, date_source FROM podcast_episodes WHERE title = \'The Old Pier\'',
        ));
    }

    public function testAFileThatCannotBeReadInTimeFailsAlone(): void
    {
        $this->mp3('Harbour/1.mp3', 'a');
        $this->mp3('Harbour/2.mp3', 'b');
        $reader = self::getContainer()->get(AudioFileReaderInterface::class);
        $slow = $this->createStub(AudioFileReaderInterface::class);
        $slow->method('read')->willReturnCallback(static fn (string $path): ReadAudioFile => str_ends_with($path, '1.mp3')
            ? throw new MediaProbeTimeoutException('too slow')
            : $reader->read($path));
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(AudioFileReaderInterface::class, $slow);

        try {
            $this->scanAndImport();
            self::fail('The message has to be tried again.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Harbour/1.mp3', $failure->getMessage());
        }

        self::assertSame(['2'], array_column($this->episodes('title'), 0));
    }

    public function testAMemberIsToldOfANewEpisodeInTheFolderOfAShow(): void
    {
        $this->mp3('Harbour/1.mp3', 'one', ['title' => 'Molen', 'date' => '2026-12-01']);
        $this->mp3('Harbour/2.mp3', 'two', ['title' => 'Kajen', 'date' => '2026-12-02']);
        $this->scanAndImport();
        $member = $this->listenerTo('Harbour');

        // One that came out before, and a file that nobody can play.
        $this->mp3('Harbour/0.mp3', 'zero', ['title' => 'Fra arkivet', 'date' => '2026-01-01']);
        $this->file('Harbour/9.mp3', 'No sound.');
        $this->scanAndImport();
        self::assertSame([], $this->news());

        // The folder gets another name in the same moment.
        rename("{$this->root}/Harbour", "{$this->root}/Havnen");
        $this->mp3('Havnen/3.mp3', 'three', ['title' => 'Broen', 'date' => '2026-12-03']);
        $this->scanAndImport();

        self::assertSame([[$member, 'Havnen', 'Broen', '1']], $this->news());
        $this->scanAndImport();
        self::assertCount(1, $this->news());
    }

    public function testEpisodesThatShareADayAreNewAndADayToComeHoldsUpNoneAfterIt(): void
    {
        $this->mp3('Harbour/1.mp3', 'one', ['title' => 'Molen', 'date' => '2026']);
        // Somebody mistyped the year.
        $this->mp3('Harbour/2.mp3', 'two', ['title' => 'Kajen', 'date' => '2062-12-03']);
        $this->scanAndImport();
        $this->listenerTo('Harbour');

        $this->mp3('Harbour/3.mp3', 'three', ['title' => 'Broen', 'date' => '2026']);
        $this->scanAndImport();

        self::assertSame(['Broen'], array_column($this->news(), 2));
    }

    /** @return string the ID of a member who wants to be told about new episodes of the show */
    private function listenerTo(string $title): string
    {
        $member = Uuid::v7()->toString();
        $this->connection()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Ove Sprogøe', ?, 'test-only', now(), now())",
            [$member, new PublicId()->toString(), $member . '@baander.app'],
        );
        $this->connection()->executeStatement('INSERT INTO user_library_access (user_id, library_id) SELECT ?, library_id FROM podcast_shows WHERE title = ?', [$member, $title]);
        $this->connection()->executeStatement('INSERT INTO podcast_show_choices (user_id, show_id, oldest_first, notify) SELECT ?, id, FALSE, TRUE FROM podcast_shows WHERE title = ?', [$member, $title]);

        return $member;
    }

    /** @return list<list<string>> who is told of which show, its newest episode, and how many there are */
    private function news(): array
    {
        return $this->connection()->fetchAllNumeric(
            "SELECT payload->>'user_id', payload->>'show_title', payload->>'episode_title', payload->>'count' FROM domain_event_outbox WHERE event_name = 'podcast.new_episodes' ORDER BY id",
        );
    }

    /** Corrects the title of a show and lets a member choose its order. */
    private function correctAndChoose(string $title): string
    {
        [$id, $publicId] = $this->connection()->fetchNumeric('SELECT id, public_id FROM podcast_shows WHERE title = ?', [$title]) ?: ['', ''];
        $this->dispatch(new CorrectShowCommand(PublicId::fromString($publicId), new ShowChange(['title' => 'Corrected'])));
        $member = Uuid::v7()->toString();
        $this->connection()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Member', ?, 'test-only', now(), now())",
            [$member, new PublicId()->toString(), $member . '@baander.app'],
        );
        $this->connection()->executeStatement('INSERT INTO podcast_show_choices (user_id, show_id, oldest_first) VALUES (?, ?, TRUE)', [$member, $id]);

        return $id;
    }

    /** @return list<array{string, ?string, ?string}> title, folder, and the ID of a show for which a member chose something, by title */
    private function showsWithChoices(): array
    {
        return $this->connection()->fetchAllNumeric('SELECT title, folder, choice.show_id FROM podcast_shows show LEFT JOIN podcast_show_choices choice ON choice.show_id = show.id ORDER BY title COLLATE "C"');
    }

    /** @return list<?string> */
    private function chapterTitles(string $episode): array
    {
        return $this->connection()->fetchFirstColumn(
            'SELECT chapter.title FROM podcast_chapters chapter JOIN podcast_episodes episode ON episode.id = chapter.episode_id WHERE episode.title = ? ORDER BY chapter.position',
            [$episode],
        );
    }

    /** @return list<array{string, ?string, ?string, ?string}> title, author, feed and folder, by title */
    private function shows(): array
    {
        return $this->connection()->fetchAllNumeric('SELECT title, author, feed_url, folder FROM podcast_shows ORDER BY title COLLATE "C"');
    }

    /** @return list<list<mixed>> */
    private function episodes(string $columns, string $order = 'published_at'): array
    {
        return $this->connection()->fetchAllNumeric("SELECT {$columns} FROM podcast_episodes ORDER BY {$order}, sort_key");
    }

    private function idOf(string $title): string
    {
        return (string) $this->connection()->fetchOne('SELECT id FROM podcast_episodes WHERE title = ? AND path IS NOT NULL', [$title]);
    }

    /** @return array<string, array{string, string}> the episode and its show by the digest of the audio, or by the episode for a copy */
    private function ids(): array
    {
        $ids = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT audio_hash, id, show_id FROM podcast_episodes ORDER BY audio_hash, created_at, id') as $row) {
            $key = isset($ids[$row['audio_hash']]) ? $row['id'] : $row['audio_hash'];
            $ids[$key] = [$row['id'], $row['show_id']];
        }

        return $ids;
    }

    /** @return array<string, array<string, array<string, mixed>>> every row an import writes, by ID, with its system version */
    private function rows(): array
    {
        return array_map(
            fn (string $table): array => $this->connection()->fetchAllAssociativeIndexed("SELECT id AS key, xmin::text AS version, * FROM $table ORDER BY id"),
            ['shows' => 'podcast_shows', 'episodes' => 'podcast_episodes', 'images' => 'images'],
        );
    }
}
