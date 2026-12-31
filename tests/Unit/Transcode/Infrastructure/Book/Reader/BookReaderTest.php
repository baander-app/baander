<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Books\UnpackedBook;
use App\Transcode\Application\Port\Document\BookChapter;
use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\BookPlace;
use App\Transcode\Application\Port\Document\BookSection;
use App\Transcode\Application\Port\Document\BookStatement;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Book\Reader\UnreadableBookException;
use App\Transcode\Infrastructure\Book\ReaderOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookReaderTest extends TestCase
{
    private const string XHTML = 'application/xhtml+xml';

    private ?UnpackedBook $book = null;

    protected function tearDown(): void
    {
        $this->book?->remove();
    }

    public function testABookOfVersion3SaysWhatItIs(): void
    {
        $statement = $this->statement(
            '<dc:title id="s">En Undertitel</dc:title><dc:title id="t">Fyret &amp;  Havet</dc:title><meta refines="#t" property="title-type">main</meta>'
            . '<dc:creator id="a">Ove Sprogøe</dc:creator><meta refines="#a" property="role" scheme="marc:relators">ill</meta><meta refines="#a" property="role" scheme="marc:relators">aut</meta><meta refines="#a" property="display-seq">2</meta>'
            . '<dc:creator id="b">Ghita Nørby</dc:creator><meta refines="#b" property="file-as">Nørby, Ghita</meta><meta refines="#b" property="display-seq">1</meta>'
            . '<dc:creator id="c">Dirch Passer</dc:creator><meta refines="#c" property="role">trl</meta>'
            . '<dc:language>da</dc:language><dc:language>en</dc:language><dc:date>2021-04-02</dc:date><meta property="dcterms:modified">2026-01-01T00:00:00Z</meta><dc:publisher>Forlaget Bølgen</dc:publisher>'
            . '<dc:description>&lt;p&gt;Et fyr&amp;nbsp;og &lt;b&gt;et&lt;/b&gt; hav.&lt;/p&gt;&lt;p&gt;Intet andet.&lt;/p&gt;</dc:description>'
            . '<meta property="belongs-to-collection" id="x">De hundrede bedste</meta><meta refines="#x" property="collection-type">set</meta>'
            . '<meta property="belongs-to-collection" id="y">Kysten</meta><meta refines="#y" property="collection-type">series</meta><meta refines="#y" property="group-position">2</meta>',
        );

        self::assertEquals(new BookStatement(
            title: 'Fyret & Havet',
            authors: [['name' => 'Ghita Nørby', 'sort' => 'Nørby, Ghita'], ['name' => 'Ove Sprogøe', 'sort' => null]],
            series: 'Kysten',
            number: '2',
            language: 'da',
            year: 2021,
            publisher: 'Forlaget Bølgen',
            description: "Et fyr og et hav.\nIntet andet.",
            identifier: 'urn:uuid:6f0c7e52-3b7e-4d0a-9a53-0d5b0c1f7a11',
        ), $statement);
    }

    public function testABookOfVersion2AndOfCalibreSaysWhatItIs(): void
    {
        $statement = $this->statement(
            '<dc:Creator opf:role="aut" opf:file-as="Nørby, Ghita">Ghita Nørby</dc:Creator><dc:creator opf:role="edt">Dirch Passer</dc:creator>'
            . '<dc:date opf:event="modification">2024-01-01</dc:date><dc:date opf:event="original-publication">1931</dc:date><dc:date opf:event="publication">1998-05</dc:date>'
            . '<meta name="calibre:series" content="Kysten"/><meta name="calibre:series_index" content="3.0"/><dc:description>Et fyr.</dc:description>',
        );

        self::assertSame([['name' => 'Ghita Nørby', 'sort' => 'Nørby, Ghita']], $statement->authors);
        self::assertSame(['Kysten', '3', 1998, 'Et fyr.'], [$statement->series, $statement->number, $statement->year, $statement->description]);
    }

    public function testABookThatSaysNothingIsRead(): void
    {
        $book = $this->read(['OEBPS/book.opf' => '<package><manifest><item id="a" href="a.xhtml"/></manifest><spine><itemref idref="a"/></spine></package>', 'OEBPS/a.xhtml' => SampleBook::section('<p>Hav</p>')]);

        self::assertEquals(new BookStatement(), $book->statement);
        self::assertSame('Hav', $book->sections[0]->text);
    }

    public function testTheContentsOfVersion3LeadToTheirPlaces(): void
    {
        $nav = SampleBook::section(
            '<nav epub:type="page-list"><ol><li><a href="one.xhtml">1</a></li></ol></nav>'
            . '<nav epub:type="toc"><h1>Indhold</h1><ol><li><a href="one.xhtml">Første <ruby>del<rt>x</rt></ruby></a><ol><li><a href="one.xhtml#second"> Anden
              del </a></li></ol></li><li><span>Tillæg</span><ol><li><a href="two.xhtml#gone">Noter</a></li><li><a href="gone.xhtml">Væk</a></li><li><a href="two.xhtml"></a></li></ol></li></ol></nav>'
            . '<nav epub:type="landmarks"><ol><li><a epub:type="index" href="one.xhtml">Register</a></li><li><a epub:type="backmatter endnotes" href="two.xhtml#n">Noter</a></li></ol></nav>',
        );
        $book = $this->read([
            'OEBPS/book.opf' => SampleBook::package(['nav.xhtml' => self::XHTML . ' properties="nav"', 'one.xhtml' => self::XHTML, 'two.xhtml' => self::XHTML], ['one.xhtml', 'two.xhtml']),
            'OEBPS/nav.xhtml' => $nav,
            'OEBPS/one.xhtml' => SampleBook::section("<p>Hav</p>\n<h2 id=\"second\"> Fyr</h2>"),
            'OEBPS/two.xhtml' => SampleBook::section('<p>Vind</p><p id="n">Noter</p>'),
        ]);

        self::assertEquals([
            new BookChapter('Første del', 0, new BookPlace(1, 0)),
            new BookChapter('Anden del', 1, new BookPlace(1, 4)),
            new BookChapter('Tillæg', 0, null),
            new BookChapter('Noter', 1, new BookPlace(2, 0)),
            new BookChapter('Væk', 1, null),
        ], $book->chapters);
        self::assertEquals(new BookPlace(2, 4), $book->backMatter, 'A part in the first half of the book is not behind the text.');
    }

    public function testTheContentsOfVersion2LeadToTheirPlaces(): void
    {
        $book = $this->read([
            'OEBPS/book.opf' => SampleBook::package(
                ['toc.ncx' => 'application/x-dtbncx+xml', 'one.xhtml' => self::XHTML, 'notes.xhtml' => self::XHTML],
                ['one.xhtml', 'notes.xhtml'],
                rest: '<guide><reference type="notes" href="notes.xhtml"/></guide>',
            ),
            'OEBPS/toc.ncx' => '<!DOCTYPE ncx PUBLIC "-//NISO//DTD ncx 2005-1//EN" "http://www.daisy.org/z3986/2005/ncx-2005-1.dtd"><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap>'
                . '<navPoint><navLabel><text>Fyr</text></navLabel><content src="one.xhtml#a"/><navPoint><navLabel><text>Noter</text></navLabel><content src="notes.xhtml"/></navPoint></navPoint></navMap></ncx>',
            'OEBPS/one.xhtml' => SampleBook::section('<p>Hav <a name="a"/>Fyr</p>'),
            'OEBPS/notes.xhtml' => SampleBook::section('<p>En lang række af noter</p>'),
        ]);

        self::assertEquals([new BookChapter('Fyr', 0, new BookPlace(1, 4)), new BookChapter('Noter', 1, new BookPlace(2, 0))], $book->chapters);
        self::assertNull($book->backMatter, 'The notes begin in the first half.');
    }

    public function testHeadingsStandForContentsThatAreMissing(): void
    {
        $book = $this->read($this->sections(['<h1>Del 1</h1><h3>Fyr</h3><p>x</p><h3> </h3><h2>Hav</h2>', '<h1>Del 2</h1>']));

        self::assertEquals([
            new BookChapter('Del 1', 0, new BookPlace(1, 0)),
            new BookChapter('Fyr', 1, new BookPlace(1, 5)),
            new BookChapter('Hav', 1, new BookPlace(1, 10)),
            new BookChapter('Del 2', 0, new BookPlace(2, 0)),
        ], $book->chapters);
    }

    public function testASectionThatCallsItselfBackMatterEndsTheText(): void
    {
        $files = $this->sections(['<p>En lang fortælling om et fyr</p>', '<p>Noter</p>']);
        $files['OEBPS/2.xhtml'] = str_replace('<body>', '<body epub:type="backmatter endnotes">', $files['OEBPS/2.xhtml']);

        self::assertEquals(new BookPlace(2, 0), $this->read($files)->backMatter);
    }

    public function testTheReadingOrderKnowsItsPagesAndTheirSizes(): void
    {
        $viewport = static fn(string $content): string => SampleBook::section('<p>x</p>', '<meta name="viewport" content="' . $content . '"/>');
        $book = $this->read([
            'OEBPS/book.opf' => SampleBook::package(
                ['a.xhtml' => self::XHTML, 'b.xhtml' => self::XHTML, 'c.svg' => 'image/svg+xml', 'd.xhtml' => self::XHTML, 'e.jpg' => 'image/jpeg', 'f.xml' => 'application/x-special fallback="i' . bin2hex('a.xhtml') . '"', 'g.json' => 'application/json'],
                [
                    'a.xhtml properties="page-spread-left"', 'b.xhtml properties="rendition:page-spread-center" linear="no"', 'c.svg properties="page-spread-right"',
                    'd.xhtml properties="rendition:layout-reflowable page-spread-left"', 'e.jpg', 'f.xml', 'g.json',
                ],
                '<meta property="rendition:layout">pre-paginated</meta>',
                spineAttributes: 'page-progression-direction="rtl"',
            ),
            'OEBPS/a.xhtml' => $viewport('width=1200, height=1600.5'),
            'OEBPS/b.xhtml' => $viewport('width=device-width'),
            'OEBPS/c.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 400"><text>x</text></svg>',
            'OEBPS/d.xhtml' => $viewport('width=1200, height=1600'),
            'OEBPS/e.jpg' => "\xFF\xD8\xFF",
            'OEBPS/f.xml' => '<x/>',
            'OEBPS/g.json' => '{}',
        ]);

        self::assertTrue($book->statement->rightToLeft);
        self::assertEquals([
            new BookSection('x', [0], true, new PageSize(1200, 1600.5), 'left'),
            new BookSection('x', [0], false, null, 'center'),
            new BookSection("\u{FFFC}", [0], true, new PageSize(300, 400), 'right'),
            new BookSection('x', [0], true),
            new BookSection("\u{FFFC}", [0], true),
            new BookSection('x', [0], true, new PageSize(1200, 1600.5)),
        ], $book->sections, 'What has no form that a browser shows is no section.');
    }

    #[DataProvider('directions')]
    public function testTheLanguageDecidesWhichWayThePagesTurnWhenTheBookDoesNotSay(string $language, string $stated, bool $isRightToLeft): void
    {
        $book = $this->read([
            'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => self::XHTML], ['a.xhtml'], $language === '' ? '' : '<dc:language>' . $language . '</dc:language>', spineAttributes: $stated),
            'OEBPS/a.xhtml' => SampleBook::section('x'),
        ]);

        self::assertSame($isRightToLeft, $book->statement->rightToLeft);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function directions(): iterable
    {
        foreach (['ar', 'ar-EG', 'he', 'iw', 'fa-IR', 'UR', 'yi', 'ckb', 'ara', 'heb', 'pa-Arab', 'az_Arab_IR', 'ku-Hebr'] as $language) {
            yield $language => [$language, '', true];
        }
        foreach (['', 'da', 'en-GB', 'ar-Latn', 'yi-Latn-US', 'sd-Deva', 'arn', 'ja'] as $language) {
            yield 'not ' . $language => [$language, '', false];
        }
        yield 'a direction that leaves it open' => ['ar', 'page-progression-direction="default"', true];
        yield 'Arabic from left to right' => ['ar', 'page-progression-direction="ltr"', false];
        yield 'Japanese from right to left' => ['ja', 'page-progression-direction="rtl"', true];
    }

    public function testNamesAreFoundThoughTheyAreWrittenInAnotherWay(): void
    {
        $book = $this->read([
            'META-INF/container.xml' => '<container><rootfiles><rootfile full-path="oebps/Book.opf"/></rootfiles></container>',
            'OEBPS/book.opf' => SampleBook::package(['text/En%20side.xhtml' => self::XHTML, 'Text/100%25.xhtml' => self::XHTML, '../../top.xhtml' => self::XHTML, 'a%20b.xhtml' => self::XHTML], ['text/En%20side.xhtml', 'Text/100%25.xhtml', '../../top.xhtml', 'a%20b.xhtml']),
            'OEBPS/Text/En side.xhtml' => SampleBook::section('En'),
            'OEBPS/Text/100%.xhtml' => SampleBook::section('To'),
            'top.xhtml' => SampleBook::section('Tre'),
            'OEBPS/a%20b.xhtml' => SampleBook::section('Fire'),
        ]);

        self::assertSame(['En', 'To', 'Tre', 'Fire'], array_column($book->sections, 'text'));
    }

    /** @param string $document its bytes */
    #[DataProvider('encodings')]
    public function testADocumentIsReadInItsEncoding(string $document, string $text): void
    {
        $files = $this->sections(['']);
        $files['OEBPS/1.xhtml'] = $document;

        self::assertSame($text, $this->read($files)->sections[0]->text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function encodings(): iterable
    {
        $page = static fn(string $declaration, string $text = 'Rødgrød'): string => $declaration . '<html xmlns="http://www.w3.org/1999/xhtml"><head><title/></head><body><p>' . $text . '</p></body></html>';
        yield 'nothing said' => [$page(''), 'Rødgrød'];
        yield 'a mark and a wrong declaration' => ["\xEF\xBB\xBF" . $page('<?xml version="1.0" encoding="iso-8859-1"?>'), 'Rødgrød'];
        yield 'UTF-16 with a mark' => ["\xFF\xFE" . mb_convert_encoding($page('<?xml version="1.0" encoding="utf-16"?>'), 'UTF-16LE', 'UTF-8'), 'Rødgrød'];
        yield 'UTF-16 without a mark' => [mb_convert_encoding($page('<?xml version="1.0"?>'), 'UTF-16BE', 'UTF-8'), 'Rødgrød'];
        yield 'a wrong UTF-16' => [$page('<?xml version="1.0" encoding="UTF-16"?>'), 'Rødgrød'];
        yield 'the characters of Windows under another name' => [mb_convert_encoding($page('<?xml version="1.0" encoding="ISO-8859-1"?>', '“Rødgrød”'), 'Windows-1252', 'UTF-8'), '“Rødgrød”'];
        yield 'an encoding that nobody knows' => [$page('<?xml version="1.0" encoding="x-unknown"?>'), 'Rødgrød'];
        yield 'bytes that are none' => [$page('', "R\xF8dt"), "R\u{FFFD}dt"];
        yield 'names for characters' => [$page('', 'A&nbsp;&mdash;&aring;&amp;&unknown;&#146;'), "A\u{A0}—å&&unknown;’"];
        yield 'entities of the document' => ['<!DOCTYPE html [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;">]>' . $page('', 'x&b;'), 'x&b;'];
        yield 'a file on the server' => ['<!DOCTYPE html [<!ENTITY a SYSTEM "file:///etc/passwd">]>' . $page('', 'x&a;'), 'x&a;'];
        yield 'no namespace' => ['<html><body><p>Hav</p></body></html>', 'Hav'];
        yield 'HTML' => ['<html><head><title/><script/></head><body><a id="x"/><p>Hav<br>Fyr & <![CDATA[<vind>]]><p>Vand</body>', 'HavFyr & <vind>Vand'];
    }

    /** Browsers read the old names as the larger sets that grew out of them, and so do books that carry them. */
    #[DataProvider('oldEncodings')]
    public function testAnOldEncodingLosesNoCharacter(string $name, string $written, string $text): void
    {
        $files = $this->sections(['']);
        $files['OEBPS/1.xhtml'] = '<?xml version="1.0" encoding="' . $name . '"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title/></head><body><p>' . $written . '</p></body></html>';

        self::assertSame($text, $this->read($files)->sections[0]->text);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function oldEncodings(): iterable
    {
        $write = static fn(string $text, string $encoding): string => (string) mb_convert_encoding($text, $encoding, 'UTF-8');
        yield 'Chinese beyond the old set' => ['gb2312', $write('朱镕基总理说', 'GB18030'), '朱镕基总理说'];
        yield 'Japanese with a mark of Windows' => ['Shift_JIS', $write('第①章 日本語', 'CP932'), '第①章 日本語'];
        yield 'Japanese under a private name' => ['x-sjis', $write('日本語', 'CP932'), '日本語'];
        yield 'Korean beyond the old set' => ['euc-kr', $write('똠방각하', 'UHC'), '똠방각하'];
        yield 'Turkish' => ['iso-8859-9', $write('ışığ “a”', 'Windows-1254'), 'ışığ “a”'];
        yield 'Thai, which mbstring does not know' => ['tis-620', "\xA1\xD2", 'กา'];
        yield 'a byte that means nothing leaves the others' => ['windows-1252', "Gr\xFC\xDFe \x81 \xE9t\xE9", "Grüße \u{81} été"];
        yield 'such a byte in an encoding of iconv' => ['tis-620', "\xA1\xFF\xD2", "ก\u{FFFD}า"];
        yield 'numbers of Windows, in tens and in sixteens' => ['utf-8', 'it&#146;s it&#x92;s &#0147;x&#x0094;', 'it’s it’s “x”'];
    }

    public function testSmartTagsOfAWordProcessorLeaveTheirWords(): void
    {
        $book = $this->read($this->sections(['<p>I <st1:place xmlns:st1="urn:x">Skagen</st1:place><o:p xmlns:o="urn:y"> bor</o:p> de</p>']));

        self::assertSame('I Skagen bor de', $book->sections[0]->text);
    }

    public function testAProtectedBookSaysWhatItIsAndNoMore(): void
    {
        $files = $this->sections(['<p>x</p>']) + ['META-INF/encryption.xml' => self::encryption('OEBPS/1.xhtml', 'http://www.w3.org/2001/04/xmlenc#aes128-cbc')];

        self::assertSame(ReaderOutcome::Protected, $this->outcome($files));
        self::assertStringContainsString(SampleBook::TITLE, (string) file_get_contents($this->book->folder . '/book.json'));
    }

    public function testAProtectedPictureIsMissingAndProtectsNothing(): void
    {
        $files = $this->sections(['<p>x</p><img src="a.png" alt="Et fyr"/>']) + [
            'OEBPS/a.png' => 'x',
            'META-INF/encryption.xml' => self::encryption('OEBPS/a.png', 'http://www.w3.org/2001/04/xmlenc#aes128-cbc'),
        ];

        self::assertSame("x\u{FFFC}", $this->read($files)->sections[0]->text);
        self::assertStringContainsString('<img alt="Et fyr"/>', $this->book->prepare()['1.xhtml'] ?? '');
    }

    /** @param array<string, string> $files */
    #[DataProvider('damages')]
    public function testADamagedBookSaysSo(array $files, ReaderOutcome $outcome): void
    {
        self::assertSame($outcome, $this->outcome($files));
    }

    /** @return iterable<string, array{array<string, string>, ReaderOutcome}> */
    public static function damages(): iterable
    {
        yield 'no package' => [['a.txt' => 'x'], ReaderOutcome::Damaged];
        yield 'an empty package' => [['OEBPS/book.opf' => ''], ReaderOutcome::Damaged];
        yield 'a package without documents' => [['OEBPS/book.opf' => SampleBook::package([], [])], ReaderOutcome::Damaged];
        yield 'more entries in the reading order than a book has' => [
            [
                'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => self::XHTML], array_fill(0, 10_001, 'a.xhtml')),
                'OEBPS/a.xhtml' => SampleBook::section('x'),
            ],
            ReaderOutcome::LimitReached,
        ];
        yield 'documents that are gone' => [['OEBPS/book.opf' => SampleBook::package(['a.xhtml' => self::XHTML], ['a.xhtml'])], ReaderOutcome::Damaged];
        yield 'a document that is too long' => [
            ['OEBPS/book.opf' => SampleBook::package(['a.xhtml' => self::XHTML], ['a.xhtml']), 'OEBPS/a.xhtml' => str_repeat('x', 4 * 1024 ** 2 + 1)],
            ReaderOutcome::LimitReached,
        ];
    }

    public function testAPageThatThePublisherForgotIsLeftOutAndTakesNoNumber(): void
    {
        $files = $this->sections(['<h1>One</h1>', '<h1>Two</h1>', '<h1>Three</h1>']);
        unset($files['OEBPS/2.xhtml']);

        $book = $this->read($files);

        self::assertSame(['One', 'Three'], array_column($book->sections, 'text'));
        self::assertEquals([new BookPlace(1, 0), new BookPlace(2, 0)], array_column($book->chapters, 'place'));
    }

    #[DataProvider('shortFiles')]
    public function testAPartOfTheTextThatWasNotUnpackedWholeIsDamage(string $file, ReaderOutcome $outcome): void
    {
        $this->book = new UnpackedBook($this->sections(['<p>One</p>', '<p>Two</p>']) + ['OEBPS/style.css' => 'p{}']);
        $list = $this->book->folder . '/entries';
        $entries = (string) file_get_contents($list);
        file_put_contents($list, preg_replace('/^(\d+) \d+ (' . bin2hex('OEBPS/' . $file) . ')$/m', '$1 5000 $2', $entries));

        self::assertSame($outcome, $this->outcomeOf($this->book));
    }

    /** @return iterable<string, array{string, ReaderOutcome}> */
    public static function shortFiles(): iterable
    {
        yield 'a document' => ['2.xhtml', ReaderOutcome::Damaged];
        yield 'the package' => ['book.opf', ReaderOutcome::Damaged];
        yield 'a style' => ['style.css', ReaderOutcome::Done];
    }

    public function testBackMatterThatOnlyLinksReachIsNotTheEndOfTheText(): void
    {
        $nav = SampleBook::section(
            '<nav epub:type="toc"><ol><li><a href="one.xhtml">Fyr</a></li></ol></nav><nav epub:type="landmarks"><ol><li><a epub:type="endnotes" href="notes.xhtml">Noter</a></li></ol></nav>',
        );
        $book = $this->read([
            'OEBPS/book.opf' => SampleBook::package(
                ['nav.xhtml' => self::XHTML . ' properties="nav"', 'one.xhtml' => self::XHTML, 'notes.xhtml' => self::XHTML],
                ['one.xhtml', 'notes.xhtml linear="no"'],
            ),
            'OEBPS/nav.xhtml' => $nav,
            'OEBPS/one.xhtml' => SampleBook::section('<p>En fortælling om et fyr</p>'),
            'OEBPS/notes.xhtml' => SampleBook::section('<p>Noter</p>'),
        ]);

        self::assertNull($book->backMatter);
    }

    private function statement(string $metadata): BookStatement
    {
        return $this->read([
            'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => self::XHTML], ['a.xhtml'], $metadata),
            'OEBPS/a.xhtml' => SampleBook::section('x'),
        ])->statement;
    }

    /**
     * @param list<string> $bodies
     *
     * @return array<string, string>
     */
    private function sections(array $bodies): array
    {
        $names = array_map(static fn(int $index): string => $index + 1 . '.xhtml', array_keys($bodies));

        return [
            'OEBPS/book.opf' => SampleBook::package(array_fill_keys($names, self::XHTML), $names),
            ...array_combine(array_map(static fn(string $name): string => 'OEBPS/' . $name, $names), array_map(SampleBook::section(...), $bodies)),
        ];
    }

    private static function encryption(string $file, string $method): string
    {
        return '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><EncryptedData xmlns="http://www.w3.org/2001/04/xmlenc#"><EncryptionMethod Algorithm="' . $method . '"/>'
            . '<CipherData><CipherReference URI="' . $file . '"/></CipherData></EncryptedData></encryption>';
    }

    /** @param array<string, string> $files */
    private function read(array $files): BookContents
    {
        $this->book?->remove();
        $this->book = new UnpackedBook($files);

        return $this->book->read();
    }

    /** @param array<string, string> $files */
    private function outcome(array $files): ReaderOutcome
    {
        $this->book = new UnpackedBook($files);

        return $this->outcomeOf($this->book);
    }

    private function outcomeOf(UnpackedBook $book): ReaderOutcome
    {
        try {
            $book->read();
        } catch (UnreadableBookException $end) {
            return $end->outcome;
        }

        return ReaderOutcome::Done;
    }
}
