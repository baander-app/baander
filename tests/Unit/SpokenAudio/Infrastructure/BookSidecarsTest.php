<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Infrastructure\BookSidecars;
use App\SpokenAudio\Infrastructure\SidecarFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class BookSidecarsTest extends TestCase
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

    /** @param array<string, string> $files */
    #[DataProvider('files')]
    public function testReadsWhatTheFilesSay(array $files, BookFacts $facts): void
    {
        $this->write($files);

        self::assertEquals($facts, $this->sidecars()->describe(Uuid::v7(), $this->folder));
    }

    /** @return iterable<string, array{array<string, string>, BookFacts}> */
    public static function files(): iterable
    {
        yield 'no files' => [[], new BookFacts()];
        yield 'Audiobookshelf: metadata.json' => [
            ['metadata.json' => json_encode([
                'title' => 'Salt Road', 'subtitle' => 'A Journey', 'authors' => ['Bodil Kjer', 'Ove Sprogøe'], 'narrators' => ['Dirch Passer'], 'series' => ['Tides #2.5', 'Coast'],
                'publishedYear' => '2004', 'publisher' => 'Harbour Press', 'description' => '<p>A road &amp; its salt.</p><p>The end.</p>', 'asin' => 'B0SAMPLE01', 'isbn' => null, 'genres' => ['Travel'],
            ], JSON_THROW_ON_ERROR)],
            new BookFacts('Salt Road', 'A Journey', ['Bodil Kjer', 'Ove Sprogøe'], ['Dirch Passer'], 'Tides', '2.5', 2004, 'Harbour Press', "A road & its salt.\nThe end.", 'B0SAMPLE01'),
        ];
        $package = <<<'XML'
            <?xml version='1.0' encoding='utf-8'?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
                <dc:title>Salt Road</dc:title>
                <dc:creator opf:role="aut">Bodil Kjer</dc:creator>
                <dc:creator opf:role="nrt">Dirch Passer</dc:creator>
                <dc:contributor opf:role="bkp">A Program</dc:contributor>
                <dc:date>2004-05-01T00:00:00+00:00</dc:date>
                <dc:publisher>Harbour Press</dc:publisher>
                <dc:description>&lt;div&gt;A road.&lt;/div&gt;</dc:description>
                <dc:identifier opf:scheme="ISBN">9780000000002</dc:identifier>
                <dc:identifier opf:scheme="AMAZON">B0SAMPLE01</dc:identifier>
                <meta name="calibre:series" content="Tides"/>
                <meta name="calibre:series_index" content="2.0"/>
              </metadata>
            </package>
            XML;
        $json = json_encode(['title' => 'Salt Road'], JSON_THROW_ON_ERROR);
        yield 'metadata.json with a byte order mark' => [['metadata.json' => "\xEF\xBB\xBF" . $json], new BookFacts('Salt Road')];
        yield 'metadata.json in UTF-16' => [['metadata.json' => "\xFF\xFE" . mb_convert_encoding($json, 'UTF-16LE')], new BookFacts('Salt Road')];
        yield 'text files in Windows-1252' => [
            ['reader.txt' => "S\xF8ren \xC5berg", 'desc.txt' => "En k\xF8l vej."],
            new BookFacts(narrators: ['Søren Åberg'], description: 'En køl vej.'),
        ];
        yield 'text files with a byte order mark' => [
            ['reader.txt' => "\xEF\xBB\xBFDirch Passer", 'desc.txt' => "\xFF\xFE" . mb_convert_encoding('A road.', 'UTF-16LE')],
            new BookFacts(narrators: ['Dirch Passer'], description: 'A road.'),
        ];
        yield 'an attribute file of macOS beside the package' => [
            ['metadata.opf' => $package, '._metadata.opf' => "\0\5\x16\7\0\2\0\0Mac OS X"],
            new BookFacts('Salt Road', null, ['Bodil Kjer'], ['Dirch Passer'], 'Tides', '2', 2004, 'Harbour Press', 'A road.', 'B0SAMPLE01', '9780000000002'),
        ];
        yield 'Calibre: metadata.opf' => [
            ['Metadata.OPF' => $package],
            new BookFacts('Salt Road', null, ['Bodil Kjer'], ['Dirch Passer'], 'Tides', '2', 2004, 'Harbour Press', 'A road.', 'B0SAMPLE01', '9780000000002'),
        ];
        yield 'metadata.json before the package, and the package before the texts' => [
            ['metadata.json' => '{"title": "Salt Way"}', 'book.opf' => $package, 'desc.txt' => 'Another text.', 'reader.txt' => 'Kirsten Walther'],
            new BookFacts('Salt Way', null, ['Bodil Kjer'], ['Dirch Passer'], 'Tides', '2', 2004, 'Harbour Press', 'A road.', 'B0SAMPLE01', '9780000000002'),
        ];
        yield 'Plex guide: desc.txt and reader.txt' => [
            ['desc.txt' => " A road.\nIts salt.\n", 'reader.txt' => "Dirch Passer, Kirsten Walther\n"],
            new BookFacts(narrators: ['Dirch Passer', 'Kirsten Walther'], description: "A road.\nIts salt."),
        ];
        yield 'files that cannot be understood' => [
            ['metadata.json' => '{"title": ["x"], "authors": "Bodil Kjer", "series": [1], "publishedYear": {}', 'metadata.opf' => '<package>', 'desc.txt' => "\0 \x01"],
            new BookFacts(),
        ];
        yield 'values of other kinds' => [
            ['metadata.json' => '{"title": ["x"], "authors": "Bodil Kjer", "series": [1], "publishedYear": 2004, "narrators": [null, "", "Dirch\u0000 Passer"]}'],
            new BookFacts(authors: ['Bodil Kjer'], narrators: ['Dirch Passer'], year: 2004),
        ];
    }

    public function testAnEntityBringsNothingFromOutsideThePackage(): void
    {
        $this->write([
            'secret' => 'not for a title',
            'metadata.opf' => '<!DOCTYPE p [<!ENTITY x SYSTEM "' . $this->folder . '/secret">]><package xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>&x;</dc:title></package>',
        ]);

        self::assertStringNotContainsString('not for a title', (string) $this->sidecars()->describe(Uuid::v7(), $this->folder)->title);
    }

    public function testThePictureNamedCoverComesFirst(): void
    {
        $this->write(['folder.jpg' => 'folder', 'back.jpg' => 'back']);
        self::assertSame('folder', $this->sidecars()->picture(Uuid::v7(), $this->folder));

        $this->write(['Cover.PNG' => 'cover']);
        self::assertSame('cover', $this->sidecars()->picture(Uuid::v7(), $this->folder));
        self::assertNull($this->sidecars()->picture(Uuid::v7(), $this->folder . '/elsewhere'));
    }

    public function testACueSheetHasTheNameOfItsAudioFile(): void
    {
        $this->write(['Salt Road.CUE' => 'sheet']);

        self::assertSame('sheet', $this->sidecars()->cueSheet(Uuid::v7(), $this->folder . '/Salt Road.m4b'));
        self::assertNull($this->sidecars()->cueSheet(Uuid::v7(), $this->folder . '/Other.m4b'));
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $name => $contents) {
            new Filesystem()->dumpFile($this->folder . '/' . $name, $contents);
        }
    }

    private function sidecars(): BookSidecars
    {
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn (Uuid $library, string $path): string => (string) file_get_contents($path));

        return new BookSidecars(new SidecarFiles($files));
    }
}
