<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BesideEpisode;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Infrastructure\PodcastSidecars;
use App\SpokenAudio\Infrastructure\SidecarFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PodcastSidecarsTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-sidecars-' . (random_bytes(6) |> bin2hex(...));
        new Filesystem()->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param array<string, string>                                           $files
     * @param array{?string, ?string, ?int, ?int, ?string, ?string}           $expected title, day, season, number, description and ID
     */
    #[DataProvider('episodes')]
    public function testReadsWhatTheFilesBesideAnEpisodeSay(array $files, array $expected): void
    {
        $this->write($files);

        $facts = $this->beside('01 Pier.mp3')->facts;

        self::assertSame($expected, [$facts->title, $facts->date?->day, $facts->season, $facts->number, $facts->description, $facts->guid]);
    }

    /** @return iterable<string, array{array<string, string>, array{?string, ?string, ?int, ?int, ?string, ?string}}> */
    public static function episodes(): iterable
    {
        $info = static fn (array $fields): string => json_encode($fields, JSON_THROW_ON_ERROR);
        $nothing = [null, null, null, null, null, null];
        yield 'no files' => [[], $nothing];
        yield 'those of another episode' => [['02 Pier.info.json' => $info(['title' => 'Another'])], $nothing];
        yield 'yt-dlp' => [
            ['01 Pier.info.json' => $info(['id' => 'h-1', 'title' => 'The Old Pier', 'timestamp' => 1772323200, 'upload_date' => '20260228', 'season_number' => 2, 'episode_number' => 7, 'description' => 'One &amp; two', 'formats' => [['id' => 1]]])],
            ['The Old Pier', '2026-03-01', 2, 7, 'One &amp; two', 'h-1'],
        ];
        yield 'yt-dlp with a day alone' => [['01 pier.INFO.JSON' => $info(['fulltitle' => 'The Old Pier', 'upload_date' => '20260228'])], ['The Old Pier', '2026-02-28', null, null, null, null]];
        yield 'a byte order mark' => [['01 Pier.info.json' => "\xEF\xBB\xBF" . $info(['title' => 'Bådehavn'])], ['Bådehavn', null, null, null, null, null]];
        yield 'values of other kinds' => [
            ['01 Pier.info.json' => $info(['title' => ['x'], 'timestamp' => 1e300, 'upload_date' => 20260231, 'season_number' => 'two', 'episode_number' => 1e9, 'description' => false])],
            $nothing,
        ];
        yield 'no JSON' => [['01 Pier.info.json' => '{"title": "The Old'], $nothing];
        yield 'JSON that is no object' => [['01 Pier.info.json' => '"The Old Pier"'], $nothing];
        yield 'Kodi' => [
            ['01 Pier.nfo' => '<?xml version="1.0"?><episodedetails><title>The Old Pier</title><season>2</season><episode>-1</episode><aired>2026-03-01</aired><plot>&lt;p&gt;One&lt;/p&gt;two</plot><uniqueid>h-1</uniqueid></episodedetails>'],
            ['The Old Pier', '2026-03-01', 2, null, "One\ntwo", 'h-1'],
        ];
        yield 'an XML text of Windows that names no encoding' => [
            ['01 Pier.nfo' => (string) iconv('UTF-8', 'Windows-1252', '<episodedetails><title>Bådehavn</title></episodedetails>')],
            ['Bådehavn', null, null, null, null, null],
        ];
        yield 'a text that is no XML' => [['01 Pier.nfo' => 'Pier'], $nothing];
        yield 'the info first, then the XML' => [
            ['01 Pier.info.json' => $info(['title' => 'Of the info']), '01 Pier.nfo' => '<episodedetails><title>Of the XML</title><episode>3</episode></episodedetails>'],
            ['Of the info', null, null, 3, null, null],
        ];
    }

    public function testAnEntityReadsNoOtherFile(): void
    {
        $this->write(['secret' => 'of the server', '01 Pier.nfo' => "<!DOCTYPE x [<!ENTITY secret SYSTEM \"file://{$this->folder}/secret\">]><x><title>&secret;</title><episode>3</episode></x>"]);

        self::assertEquals(new EpisodeFacts(number: 3), $this->beside('01 Pier.mp3')->facts);
    }

    public function testThePictureOfAnEpisodeHasItsNameAndThatOfAShowOneOfThree(): void
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);
        $picture = (string) ob_get_clean();
        $this->write(['01 Pier.PNG' => $picture, '02 Pier.jpg' => 'no picture', 'poster.jpg' => 'poster']);

        self::assertSame(hash('xxh128', $picture), $this->beside('01 Pier.mp3')->coverHash);
        self::assertSame($picture, $this->sidecars()->episodePicture(Uuid::v7(), $this->folder . '/01 Pier.mp3'));
        self::assertNull($this->beside('02 Pier.mp3')->coverHash);
        self::assertSame('poster', $this->sidecars()->showPicture(Uuid::v7(), $this->folder));
        $this->write(['Folder.jpg' => 'folder']);
        self::assertSame('folder', $this->sidecars()->showPicture(Uuid::v7(), $this->folder));
    }

    public function testReadsWhatTheFilesInTheFolderSayOfTheShow(): void
    {
        self::assertEquals(new ShowFacts(), $this->sidecars()->describeShow(Uuid::v7(), $this->folder));

        $this->write([
            'tvshow.nfo' => '<tvshow><title>Harbour Talk</title><studio>Coast Radio</studio></tvshow>',
            'album.nfo' => '<album><title>Another</title><review>Boats &amp; piers.</review></album>',
        ]);

        self::assertEquals(new ShowFacts('Harbour Talk', 'Coast Radio', 'Boats & piers.'), $this->sidecars()->describeShow(Uuid::v7(), $this->folder));
    }

    private function beside(string $name): BesideEpisode
    {
        $path = $this->folder . '/' . $name;

        return $this->sidecars()->besideEpisodes(Uuid::v7(), [$path])[$path];
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $name => $contents) {
            new Filesystem()->dumpFile($this->folder . '/' . $name, $contents);
        }
    }

    private function sidecars(): PodcastSidecars
    {
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn (Uuid $library, string $path): string => (string) file_get_contents($path));

        return new PodcastSidecars(new SidecarFiles($files));
    }
}
