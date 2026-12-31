<?php

declare(strict_types=1);

namespace App\Tests\Integration\Books;

use App\Books\Application\Command\BookChange;
use App\Books\Application\Command\CorrectBookCommand;
use App\Books\Application\Command\JoinBooksCommand;
use App\Books\Application\Command\SeparateBookFileCommand;
use App\Books\Application\Service\BookIngest;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Books\ScansBookFolder;
use App\Tests\Fixtures\Books\ScriptedBooks;
use App\Tests\Fixtures\Comic\SampleComic;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

/** Scans a folder of books and imports what the scan published; what the files hold is scripted. */
final class BookImportTest extends KernelTestCase
{
    use ScansBookFolder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->makeLibrary();
    }

    public function testABookIsWhatItsFileSaysAndItsTextIsKept(): void
    {
        $this->file('fyr.epub', ScriptedBooks::script(
            [
                'title' => 'Fyrmesteren', 'authors' => ['Ghita Nørby', 'Ove Sprogøe'], 'series' => 'Havnen', 'number' => '2.0', 'language' => 'da',
                'year' => 2019, 'publisher' => 'Strandforlaget', 'description' => "Et fyr.\nEn ø.", 'identifier' => 'urn:isbn:9788700000001', 'rightToLeft' => false,
            ],
            ["\u{FFFC}", ['text' => self::tale('Fyr'), 'blocks' => [0, 40]], ['text' => 'Noter', 'linear' => false]],
            [['Første aften', 2, 0]],
            backMatter: [3, 0],
            cover: 'lighthouse',
        ));

        $this->scanAndImport();

        self::assertSame(
            [['Fyrmesteren', '["Ghita Nørby", "Ove Sprogøe"]', 'Havnen', '2', 2019, 'Strandforlaget', 'da', "Et fyr.\nEn ø.", 'fyrmesteren']],
            $this->connection()->fetchAllNumeric('SELECT title, authors, series, series_number, published_year, publisher, language, description, title_key FROM books'),
        );
        $length = mb_strlen(self::tale('Fyr'));
        self::assertSame(
            [['readable', $length + 1, 1, true, 'urn:isbn:9788700000001', "[[1], [{$length}], [5, false]]", '[["Første aften", 0, 2, 0]]', '[3, 0]']],
            $this->connection()->fetchAllNumeric("SELECT condition, character_count, rules_version, cover_image_id IS NOT NULL, identifier, layout ->> 'sections', layout ->> 'chapters', layout ->> 'backMatter' FROM book_files"),
        );
        self::assertSame(['book'], $this->column('SELECT imageable_type FROM images WHERE id IN (SELECT cover_image_id FROM book_files)'));
        self::assertSame([[1, "\u{FFFC}", '[]'], [2, self::tale('Fyr'), '[0, 40]'], [3, 'Noter', '[]']], $this->connection()->fetchAllNumeric('SELECT section, text, blocks FROM book_section_texts ORDER BY section'));
        self::assertSame([2, 2, 3], $this->column('SELECT section FROM book_passages ORDER BY section, start_index'));
    }

    /** With the programs of the image, as a queue worker reads it. */
    public function testARealFileIsFiledWithWhatItStates(): void
    {
        SampleBook::write($this->root . '/fyr.epub', [
            'OEBPS/book.opf' => SampleBook::package(
                ['1.xhtml' => 'application/xhtml+xml', '2.xhtml' => 'application/xhtml+xml', 'hav.png' => 'image/png properties="cover-image"'],
                ['1.xhtml', '2.xhtml linear="no"'],
                '<dc:creator>Ghita Nørby</dc:creator><dc:language>da</dc:language><meta name="calibre:series" content="Havnen"/><meta name="calibre:series_index" content="2.0"/>',
            ),
            'OEBPS/1.xhtml' => SampleBook::section("<h1>Første aften</h1>\n<p>Fyret blin\u{AD}kede <em>to</em>   gange.</p><img src=\"hav.png\" alt=\"\"/>"),
            'OEBPS/2.xhtml' => SampleBook::section('<p>Noter</p>'),
            'OEBPS/hav.png' => SampleComic::page('png', 300, 450, 0, 0, 200),
        ]);
        [$message] = $this->scan();

        $import = static::getContainer()->get(BookIngest::class)->import($this->library->getId(), 'book', $message->files);

        self::assertSame([[$this->root . '/fyr.epub'], []], [$import->importedPaths, $import->failures]);
        self::assertSame(
            [[SampleBook::TITLE, '["Ghita Nørby"]', 'Havnen', '2', 'da', 'readable', '[[39], [5, false]]', '[["Første aften", 0, 1, 0]]', true]],
            $this->connection()->fetchAllNumeric("SELECT title, authors, series, series_number, language, condition, layout ->> 'sections', layout ->> 'chapters', cover_image_id IS NOT NULL FROM books JOIN book_files ON book_id = books.id"),
        );
        self::assertSame(["Første aften Fyret blin\u{AD}kede to gange.\u{FFFC}", 'Noter'], $this->column('SELECT text FROM book_section_texts ORDER BY section'));
        self::assertSame(["Første aften \nFyret blinkede to gange.", 'Noter'], $this->column('SELECT text FROM book_passages ORDER BY section'));
    }

    public function testTheScanTakesBooksAloneAndSaysHowManyPdfFilesItLeftOut(): void
    {
        $this->file('fyr.epub', self::book('Fyrmesteren'));
        $this->file('blad.pdf', '%PDF-1.7');
        $this->file('hæfte.pdf', '%PDF-1.7 2');
        $this->file('serie.cbz', "PK\x03\x04");

        $this->scanAndImport();

        self::assertStringContainsString('1 files discovered', $this->scanOutput);
        self::assertStringContainsString('2 PDF files were left out', $this->scanOutput);
        self::assertSame(['Fyrmesteren'], $this->column('SELECT title FROM books'));
        self::assertSame(['pdf_files_left_out' => 2], array_intersect_key(
            json_decode($this->connection()->fetchOne("SELECT payload FROM domain_event_outbox WHERE event_name = 'library.scan_completed' ORDER BY id DESC LIMIT 1"), true),
            ['pdf_files_left_out' => true],
        ));
    }

    public function testAnEmptyFolderInPlaceOfADriveKeepsTheBooksOfALibrary(): void
    {
        $this->file('fyr.epub', self::book('Fyrmesteren'));
        $this->scanAndImport();
        new Filesystem()->remove($this->root . '/fyr.epub');
        $this->file('poster.jpg', 'written by another program');

        $tester = $this->runScan();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('None of the files that earlier', $tester->getDisplay());
        self::assertSame([true], $this->column('SELECT available FROM library_file_index'));
    }

    public function testFilesWithTheSameTextAreOneBookHoweverTheyDivideIt(): void
    {
        $text = self::tale('Fyr');
        $this->file('a.epub', ScriptedBooks::script(['title' => 'Fyrmesteren', 'authors' => ['Ghita Nørby']], [$text]));
        $this->scanAndImport();
        $this->file('b.epub', ScriptedBooks::script(['title' => 'Fyrmesteren (ny udgave)', 'series' => 'Havnen'], ["\u{FFFC}", mb_substr($text, 0, 700), mb_substr($text, 700)], cover: 'new'));
        $this->file('c.epub', self::book('Havnefogeden'));

        $this->scanAndImport();

        self::assertSame([['Fyrmesteren', 'Havnen', 2], ['Havnefogeden', null, 1]], $this->books());
    }

    public function testABookOfAFewWordsJoinsOnlyTheSameFile(): void
    {
        $this->file('bind 1.epub', $volume = ScriptedBooks::script(['title' => 'Bind 1'], ["\u{FFFC}", "\u{FFFC}"]));
        $this->file('bind 2.epub', ScriptedBooks::script(['title' => 'Bind 2'], ["\u{FFFC}", "\u{FFFC}"]));
        $this->file('2026/bind 1.epub', $volume);

        $this->scanAndImport();

        self::assertSame([['Bind 1', null, 2], ['Bind 2', null, 1]], $this->books());
    }

    public function testARenamedFileKeepsItsBookAndIsNotReadAgain(): void
    {
        $this->file('fyr.epub', ScriptedBooks::script([], [self::tale('Fyr')]));
        $this->scanAndImport();
        [$book] = $this->column('SELECT id FROM books');
        self::assertSame([['fyr', null, 1]], $this->books());

        $this->rename('fyr.epub', 'Ghita Nørby/Fyrmesteren - Ghita Nørby.epub');
        $this->scanAndImport();

        self::assertSame(1, $this->reader->reads);
        self::assertSame([$book], $this->column('SELECT id FROM books'));
        self::assertSame([['Fyrmesteren', '["Ghita Nørby"]']], $this->connection()->fetchAllNumeric('SELECT title, authors FROM books'));
        self::assertSame(['Ghita Nørby/Fyrmesteren - Ghita Nørby.epub'], $this->column('SELECT relative_path FROM book_files'));
    }

    public function testAFileWhosePackageAndNameChangedAtOnceIsStillTheSame(): void
    {
        $this->file('fyr.epub', ScriptedBooks::script(['title' => 'fyrmesteren'], [self::tale('Fyr')]));
        $this->file('havn.epub', self::book('Havnefogeden'));
        $this->scanAndImport();
        $files = $this->column('SELECT id FROM book_files ORDER BY id');

        new Filesystem()->remove($this->root . '/fyr.epub');
        $this->file('Fyrmesteren.epub', ScriptedBooks::script(['title' => 'Fyrmesteren', 'authors' => ['Ghita Nørby']], [self::tale('Fyr')]));
        $this->scanAndImport();

        self::assertSame($files, $this->column('SELECT id FROM book_files ORDER BY id'));
        self::assertSame([['Fyrmesteren', null, 1], ['Havnefogeden', null, 1]], $this->books());
    }

    public function testFilesThatSwapTheirNamesKeepTheirBooks(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Havnefogeden'));
        $this->scanAndImport();
        $books = $this->connection()->fetchAllKeyValue('SELECT title, id FROM books ORDER BY title');

        $this->rename('a.epub', 'c');
        $this->rename('b.epub', 'a.epub');
        $this->rename('c', 'b.epub');
        $this->scanAndImport();

        self::assertSame($books, $this->connection()->fetchAllKeyValue('SELECT title, id FROM books ORDER BY title'));
        self::assertSame(['b.epub', 'a.epub'], $this->column('SELECT file.relative_path FROM book_files file JOIN books book ON book.id = file.book_id ORDER BY book.title'));
        self::assertSame(2, $this->reader->reads);
    }

    public function testACorrectedTextAtTheSamePathStaysTheSameBook(): void
    {
        $this->file('fyr.epub', self::book('Fyrmesteren'));
        $this->scanAndImport();
        $books = $this->column('SELECT id FROM books');

        $this->file('fyr.epub', ScriptedBooks::script(['title' => 'Fyrmesteren'], [str_replace('to gange', 'tre gange', self::tale('Fyrmesteren'))]));
        $this->scanAndImport();

        self::assertSame($books, $this->column('SELECT id FROM books'));
        self::assertStringContainsString('tre gange', $this->column('SELECT text FROM book_section_texts')[0]);
        self::assertSame([0], $this->column("SELECT count(*) FROM book_passages WHERE text LIKE '%to gange%'"));
    }

    public function testAnotherBookThatTakesThePlaceOfOneOfTwoFilesIsABookOfItsOwn(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Fyrmesteren', 'Fyrmesteren, 2. udgave'));
        $this->scanAndImport();
        self::assertSame([['Fyrmesteren', null, 2]], $this->books());

        $this->file('b.epub', self::book('Havnefogeden'));
        $this->scanAndImport();

        self::assertSame([['Fyrmesteren', null, 1], ['Havnefogeden', null, 1]], $this->books());
    }

    #[DataProvider('scansBetween')]
    public function testACopyThatWasDeletedDoesNotTakeTheBookOfACorrectedFile(bool $isScannedBetween): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Fyrmesteren', 'Fyrmesteren, 2. udgave'));
        $this->file('c.epub', self::book('Havnefogeden'));
        $this->scanAndImport();
        $book = $this->id('Fyrmesteren')->toString();

        new Filesystem()->remove($this->root . '/a.epub');
        if ($isScannedBetween) {
            $this->scanAndImport();
        }
        $this->file('b.epub', ScriptedBooks::script(['title' => 'Fyrmesteren'], [str_replace('to gange', 'tre gange', self::tale('Fyrmesteren'))]));
        $this->scanAndImport();

        self::assertSame([['Fyrmesteren', null, 2], ['Havnefogeden', null, 1]], $this->books());
        self::assertSame([$book], $this->column("SELECT book.public_id FROM books book JOIN book_files file ON file.book_id = book.id WHERE file.relative_path = 'b.epub'"));

        $this->file('b.epub', self::book('Havnefogeden'));
        $this->scanAndImport();
        self::assertSame([['Fyrmesteren', null, 1], ['Havnefogeden', null, 2]], $this->books(), 'The deleted file can return as the book that it was.');
    }

    /** @return iterable<string, array{bool}> */
    public static function scansBetween(): iterable
    {
        yield 'found missing by a scan before' => [true];
        yield 'deleted when the other was corrected' => [false];
    }

    public function testAFileThatOnlyNowHasTheTextOfAnotherBookJoinsItUnlessItWasCorrected(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Udkast'));
        $this->file('c.epub', self::book('Kladde'));
        $this->scanAndImport();
        $this->dispatch(new CorrectBookCommand($this->id('Kladde'), new BookChange(['title' => 'Min kladde'])));

        $this->file('b.epub', self::book('Fyrmesteren', 'Fyrmesteren 2'));
        $this->file('c.epub', self::book('Fyrmesteren', 'Fyrmesteren 3'));
        $this->scanAndImport();

        self::assertSame([['Fyrmesteren', null, 2], ['Min kladde', null, 1]], $this->books());
    }

    public function testWhatCannotBeOpenedIsListedWithItsReasonAndReadAgainByAFullRescan(): void
    {
        $this->file('skadet.epub', ScriptedBooks::script([], [], outcome: DocumentOutcome::Damaged));
        $this->file('for stor.epub', ScriptedBooks::script([], [], outcome: DocumentOutcome::LimitReached));
        $this->file('beskyttet.epub', ScriptedBooks::script(['title' => 'Den lukkede bog', 'authors' => ['Ove Sprogøe']], [], outcome: DocumentOutcome::Encrypted));
        $this->file('ingen bog.epub', 'Not an archive');

        $this->scanAndImport();

        $states = 'SELECT book.title, file.condition, file.numbering, book.authors FROM books book JOIN book_files file ON file.book_id = book.id ORDER BY book.title';
        self::assertSame([
            ['Den lukkede bog', 'protected', null, '["Ove Sprogøe"]'],
            ['for stor', 'damaged', null, '[]'],
            ['ingen bog', 'damaged', null, '[]'],
            ['skadet', 'damaged', null, '[]'],
        ], $this->connection()->fetchAllNumeric($states));

        $reads = $this->reader->reads;
        $this->scanAndImport();
        self::assertSame($reads, $this->reader->reads);
        $this->scanAndImport(rescan: true);
        self::assertSame(2 * $reads, $this->reader->reads);
    }

    public function testAFileThatOlderRulesReadIsReadAgainByTheNextScan(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Havnefogeden'));
        $this->file('beskyttet.epub', ScriptedBooks::script(['title' => 'Den lukkede bog'], [], outcome: DocumentOutcome::Encrypted));
        $this->scanAndImport();
        $this->connection()->executeStatement("UPDATE book_files SET rules_version = 0, numbering = 'old' WHERE relative_path = 'a.epub'");
        $this->connection()->executeStatement("UPDATE book_files SET rules_version = 0 WHERE relative_path = 'beskyttet.epub'");

        $this->scanAndImport();

        self::assertSame(5, $this->reader->reads, 'Newer rules can read what older ones could not.');
        self::assertSame([1, 1, 1], $this->column('SELECT rules_version FROM book_files'));
        self::assertSame([0], $this->column("SELECT count(*) FROM book_files WHERE numbering = 'old'"));
    }

    public function testCorrectionsStayWhateverTheFileSaysLater(): void
    {
        $this->file('fyr.epub', self::book('Fyrmesteren'));
        $this->scanAndImport();
        $this->dispatch(new CorrectBookCommand($this->id('Fyrmesteren'), new BookChange(['title' => 'Fyrmesterens datter', 'series' => 'Havnen', 'seriesNumber' => '2'])));

        $this->file('fyr.epub', ScriptedBooks::script(['title' => 'fyr_mester', 'authors' => ['Ghita Nørby'], 'series' => 'Skrald', 'number' => '9'], [self::tale('Fyrmesteren')]));
        $this->scanAndImport();

        self::assertSame(
            [['Fyrmesterens datter', '["Ghita Nørby"]', 'Havnen', '2']],
            $this->connection()->fetchAllNumeric('SELECT title, authors, series, series_number FROM books'),
        );
    }

    public function testAJoinOfAnAdministratorStaysWhenAFileIsReplaced(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Fyrmester 2'));
        $this->scanAndImport();
        $this->dispatch(new JoinBooksCommand($this->id('Fyrmesteren'), $this->id('Fyrmester 2')));
        self::assertSame([['Fyrmesteren', null, 2]], $this->books());

        $this->file('b.epub', self::book('Fyrmester 3'));
        $this->scanAndImport();
        $this->scanAndImport(rescan: true);

        self::assertSame([['Fyrmesteren', null, 2]], $this->books());
    }

    public function testASeparationOfAnAdministratorStaysThoughTheTextIsTheSame(): void
    {
        $this->file('a.epub', self::book('Fyrmesteren'));
        $this->file('b.epub', self::book('Fyrmesteren', 'Fyrmesteren til skolen'));
        $this->scanAndImport();
        $file = $this->column("SELECT public_id FROM book_files WHERE relative_path = 'b.epub'")[0];

        $this->dispatch(new SeparateBookFileCommand($this->id('Fyrmesteren'), PublicId::fromString($file)));
        $this->connection()->executeStatement('UPDATE book_files SET rules_version = 0');
        $this->scanAndImport();

        self::assertSame([['Fyrmesteren', null, 1], ['Fyrmesteren til skolen', null, 1]], $this->books());
    }

    public function testACoverThatAFileGaveUpIsRemoved(): void
    {
        $this->file('fyr.epub', ScriptedBooks::script(['title' => 'Fyrmesteren'], [self::tale('Fyr')], cover: 'one'));
        $this->scanAndImport();
        $covers = $this->column('SELECT path FROM images');
        self::assertCount(1, $covers);

        $this->file('fyr.epub', ScriptedBooks::script(['title' => 'Fyrmesteren'], [self::tale('Fyr')], cover: 'two'));
        $this->scanAndImport();

        self::assertCount(1, $this->column('SELECT path FROM images'));
        self::assertNotSame($covers, $this->column('SELECT path FROM images'));
    }

    /** @param string $text names the text of the book */
    private static function book(string $text, ?string $title = null): string
    {
        return ScriptedBooks::script(['title' => $title ?? $text], [self::tale($text)]);
    }

    private function id(string $title): PublicId
    {
        return PublicId::fromString($this->connection()->fetchOne('SELECT public_id FROM books WHERE title = ?', [$title]));
    }

    private function dispatch(object $command): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($command);
    }

    /** @return list<array{string, ?string, int}> title, series and number of files */
    private function books(): array
    {
        return $this->connection()->fetchAllNumeric('SELECT title, series, (SELECT count(*) FROM book_files file WHERE file.book_id = book.id) FROM books book ORDER BY title');
    }
}
