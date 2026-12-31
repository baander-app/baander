<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Tests\Fixtures\Books\HostileBook;
use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Comic\SampleComic;
use App\Transcode\Application\Port\BookPreparationInterface;
use App\Transcode\Application\Port\Document\BookPlace;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\Book\BookArchive;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/** Runs the image's archive reader, PHP and FFmpeg under the image's launcher, as a queue worker and the media worker do. */
final class BookArchiveTest extends TestCase
{
    private const string XHTML = 'application/xhtml+xml';

    private string $folder;
    private string $path;

    /** @var list<string> */
    private array $faults = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-books-test-' . bin2hex(random_bytes(8));
        $this->path = $this->folder . '/Fyret.epub';
        mkdir($this->folder . '/run', 0700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        self::assertSame([], glob(sys_get_temp_dir() . '/baander-book-*'), 'No scratch folder outlives its call.');
        self::assertSame([], $this->faults, 'The reader expected everything that it met.');
    }

    public function testABookAnswersItsContentsItsCoverAndItsPreparedForm(): void
    {
        $font = 'OTTO' . random_bytes(3000);
        $key = sha1('urn:uuid:6f0c7e52-3b7e-4d0a-9a53-0d5b0c1f7a11', true);
        $this->write(
            [
                '1.xhtml' => SampleBook::section('<h1 id="start">Fyret</h1><p>Vinden tog til.</p><img src="hav.png" alt="Havet"/>', '<link rel="stylesheet" href="book.css"/>'),
                '2.xhtml' => SampleBook::section('<h1>Noter</h1>', attributes: 'lang="da"'),
                'book.css' => '@font-face{font-family:f;src:url(f.otf)}p{font-family:f}',
                'hav.png' => SampleComic::page('png', 300, 450, 0, 0, 200),
                'unused.png' => SampleComic::page('png', 10, 10, 0, 0, 0),
                'f.otf' => (substr($font, 0, 1040) ^ str_pad('', 1040, $key)) . substr($font, 1040),
            ],
            '<dc:creator>Ghita Nørby</dc:creator><meta name="cover" content="i' . bin2hex('hav.png') . '"/>',
            ['META-INF/encryption.xml' => '<encryption><EncryptedData><EncryptionMethod Algorithm="http://www.idpf.org/2008/embedding"/><CipherData><CipherReference URI="OEBPS/f.otf"/></CipherData></EncryptedData></encryption>'],
        );
        $books = $this->books();

        $contents = $books->read($this->path);
        $cover = $books->cover($this->path, 200);
        $outcome = $books->prepare($this->path, $this->folder . '/run', static fn(): bool => true);

        self::assertSame([DocumentOutcome::Done, SampleBook::TITLE, 'Ghita Nørby'], [$contents->outcome, $contents->statement->title, $contents->statement->authors[0]['name']]);
        self::assertSame(["FyretVinden tog til.\u{FFFC}", 'Noter'], array_column($contents->sections, 'text'));
        self::assertEquals([new BookPlace(1, 0), new BookPlace(2, 0)], array_column($contents->chapters, 'place'));
        self::assertSame([200, 300, IMAGETYPE_JPEG], array_slice((array) getimagesizefromstring($cover->jpeg), 0, 3));
        self::assertSame(DocumentOutcome::Done, $outcome);
        $prepared = $this->folder . '/run/' . BookPreparationInterface::PREPARED;
        self::assertSame(['1.xhtml', '2.xhtml', 'r/1.otf', 'r/2.png', 's/1.css'], self::files($prepared), 'What no section shows is not there.');
        self::assertStringEqualsFile($prepared . '/r/1.otf', $font);
        self::assertStringContainsString('<img src="r/2.png" alt="Havet"/>', (string) file_get_contents($prepared . '/1.xhtml'));
        self::assertSame([0755, 0644], [fileperms($prepared) & 0777, fileperms($prepared . '/r/2.png') & 0777], 'The web server reads the files.');
    }

    /** @param array<string, string> $files */
    #[DataProvider('covers')]
    public function testTheCoverIsFoundWhereABookHidesIt(array $files, string $rest = '', string $metadata = ''): void
    {
        $this->write($files, $metadata, rest: $rest);

        self::assertSame([30, 45, IMAGETYPE_JPEG], array_slice((array) getimagesizefromstring($this->books()->cover($this->path, 600)->jpeg), 0, 3));
    }

    /** @return iterable<string, array{0: array<string, string>, 1?: string, 2?: string}> */
    public static function covers(): iterable
    {
        $picture = SampleComic::page('jpg', 30, 45, 200, 0, 0);
        yield 'in a page that the guide names' => [
            ['a.xhtml' => SampleBook::section(str_repeat('x', 300)), 'title.xhtml' => SampleBook::section('<img src="pic/1.jpg"/>'), 'pic/1.jpg' => $picture],
            '<guide><reference type="cover" href="title.xhtml"/></guide>',
        ];
        yield 'in a drawing on the first page' => [
            ['a.xhtml' => SampleBook::section('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="1.jpg"/></svg>'), '1.jpg' => $picture],
        ];
        yield 'in the address of a picture in a drawing' => [
            ['a.xhtml' => SampleBook::section('x'), 'cover.svg' => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="data:image/jpeg;base64,' . base64_encode($picture) . '"/></svg>'],
            '',
            '<meta name="cover" content="i' . bin2hex('cover.svg') . '"/>',
        ];
        yield 'behind one that is no picture' => [
            ['a.xhtml' => SampleBook::section(str_repeat('x', 300)), '1.png' => 'no picture', 'front-cover.jpg' => $picture],
            '',
            '<meta name="cover" content="i' . bin2hex('1.png') . '"/>',
        ];
    }

    public function testABookWithoutACoverHasNone(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);

        self::assertSame([DocumentOutcome::Damaged, ''], [$this->books()->cover($this->path, 600)->outcome, $this->books()->cover($this->path, 600)->jpeg]);
    }

    public function testAHostileBookIsPreparedWithoutWhatItTries(): void
    {
        HostileBook::write($this->path);

        self::assertSame(DocumentOutcome::Done, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
        self::assertCount(6, glob($this->folder . '/run/prepared/*.xhtml') ?: []);
        self::assertSame(['.', '..', 'Fyret.epub', 'run'], scandir($this->folder));
    }

    public function testNamesThatLeadOutOfTheArchiveLeadNowhere(): void
    {
        $write = fn(string ...$spine) => SampleBook::write($this->path, [
            'OEBPS/book.opf' => SampleBook::package(['../../../../../../etc/passwd' => self::XHTML, 'a.xhtml' => self::XHTML], $spine),
            'OEBPS/a.xhtml' => SampleBook::section('<p>x</p><img src="../../../../../../etc/hostname"/>', '<link rel="stylesheet" href="../../../../../../etc/passwd"/>'),
            '../../../escaped.xhtml' => 'x',
            '/etc/absolute.xhtml' => 'x',
        ]);

        $write('a.xhtml');
        self::assertSame(["x\u{FFFC}"], array_column($this->books()->read($this->path)->sections, 'text'));
        self::assertSame(DocumentOutcome::Done, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
        self::assertSame(['1.xhtml'], self::files($this->folder . '/run/prepared'));
        $write('../../../../../../etc/passwd', 'a.xhtml');
        self::assertSame(["x\u{FFFC}"], array_column($this->books()->read($this->path)->sections, 'text'), 'What is not in the archive is left out.');
    }

    /** @param callable(): string $document */
    #[DataProvider('growing')]
    public function testADocumentThatGrowsEndsAtALimitOrIsReadAndNeverEndsTheCaller(callable $document, DocumentOutcome $read, DocumentOutcome $prepared): void
    {
        $this->write(['a.xhtml' => $document()]);

        self::assertSame($read, $this->books()->read($this->path)->outcome);
        self::assertSame($prepared, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
    }

    /** @return iterable<string, array{callable(): string, DocumentOutcome, DocumentOutcome}> */
    public static function growing(): iterable
    {
        [$done, $limit] = [DocumentOutcome::Done, DocumentOutcome::LimitReached];
        $fill = static function (string $part): string {
            $count = intdiv(4 * 1024 ** 2 - 1000, strlen($part));

            return SampleBook::section(str_repeat($part, $count));
        };
        $entities = array_map(static function (int $level): string {
            $reference = '&' . chr(97 + $level) . ';';

            return '<!ENTITY ' . chr(98 + $level) . ' "' . str_repeat($reference, 10) . '">';
        }, range(0, 9));
        yield 'elements in elements' => [static fn(): string => $fill('<b>'), $limit, $limit];
        yield 'elements beside elements' => [static fn(): string => $fill('<b></b>'), $done, $done];
        yield 'elements that HTML has to read' => [static fn(): string => $fill('<b></b>') . '<br>', $limit, $limit];
        yield 'attributes' => [static fn(): string => $fill('<b title="&#x41;"/>'), $done, $done];
        yield 'short lengths that become long ones' => [static fn(): string => SampleBook::section('x', '<style>p{margin:' . str_repeat('1vmin ', 600_000) . '}</style>'), $done, $limit];
        yield 'entities of entities' => [static fn(): string => '<!DOCTYPE html [<!ENTITY a "' . str_repeat('a', 1000) . '">' . implode('', $entities) . ']><html xmlns="http://www.w3.org/1999/xhtml"><body>&k;</body></html>', $done, $done];
        yield 'a comment that never ends' => [static fn(): string => SampleBook::section('<!--' . str_repeat('-', 4_000_000)), $limit, $limit];
    }

    public function testSheetsThatImportOneAnotherEndAtALimit(): void
    {
        $files = ['a.xhtml' => SampleBook::section('x', '<link rel="stylesheet" href="0.css"/>')];
        foreach (range(0, 6) as $level) {
            $files[$level . '.css'] = str_repeat('@import "' . ($level + 1) . '.css";', 20);
        }
        $files['7.css'] = str_repeat('p{color:red}', 100);
        $this->write($files);

        self::assertSame(DocumentOutcome::LimitReached, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
    }

    public function testAnArchiveThatExpandsWithoutEndStopsAtALimit(): void
    {
        $zeros = str_repeat("\0", 8 * 1024 ** 2);
        $files = ['a.xhtml' => SampleBook::section('x')];
        foreach (range(1, 40) as $number) {
            $files[$number . '.css'] = $zeros;
        }
        $this->write($files);
        self::assertSame(DocumentOutcome::LimitReached, $this->books()->read($this->path)->outcome, 'More than 64 MiB of text.');

        $archive = new ZipArchive();
        $archive->open($this->path);
        for ($number = 0; $number <= 10_000; ++$number) {
            $archive->addFromString('x/' . $number, '');
        }
        $archive->close();
        self::assertSame(DocumentOutcome::LimitReached, $this->books()->read($this->path)->outcome, 'More than 10,000 files.');
    }

    public function testAPictureThatExpandsWithoutEndIsMissing(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('<img src="a.png"/><img src="b.png"/>'), 'a.png' => "\x89PNG\r\n\x1A\n" . str_repeat("\0", 65 * 1024 ** 2), 'b.png' => SampleComic::page('png', 10, 10, 0, 0, 0)]);

        self::assertSame(DocumentOutcome::Done, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
        self::assertSame(['1.xhtml', 'r/2.png'], self::files($this->folder . '/run/prepared'));
    }

    public function testWhatIsNoZipIsDamagedAndNoProgramLooksAtIt(): void
    {
        file_put_contents($this->path, SampleComic::rar5(['META-INF/container.xml' => '<container/>']));

        self::assertSame(DocumentOutcome::Damaged, $this->books()->read($this->path)->outcome);
        self::assertSame(DocumentOutcome::Damaged, $this->books()->cover($this->path, 600)->outcome);
        self::assertSame(DocumentOutcome::Damaged, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
    }

    /** Its directory stands at the end, so what is left of it is read from the start, and lists only what is there. */
    #[DataProvider('cuts')]
    public function testACutArchiveIsDamagedAndSaysWhatBookItIs(float $share): void
    {
        $page = static fn(): string => random_bytes(20_000) |> bin2hex(...) |> SampleBook::section(...);
        $this->write(['a.xhtml' => $page(), 'b.xhtml' => $page(), 'c.xhtml' => $page()]);
        $archive = (string) file_get_contents($this->path);
        file_put_contents($this->path, substr($archive, 0, (int) (strlen($archive) * $share)));

        $contents = $this->books()->read($this->path);

        self::assertSame([DocumentOutcome::Damaged, SampleBook::TITLE, []], [$contents->outcome, $contents->statement->title, $contents->sections]);
        self::assertSame(DocumentOutcome::Damaged, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
    }

    /** @return iterable<string, array{float}> */
    public static function cuts(): iterable
    {
        yield 'in the first document' => [0.2];
        yield 'in the last document' => [0.9];
        yield 'in the directory' => [0.995];
    }

    /** All documents are there, but nobody can say what else was. */
    #[DataProvider('lostEnds')]
    public function testAnArchiveThatLostItsDirectoryIsDamagedThoughItsDocumentsAreWhole(string $last): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);
        $archive = new ZipArchive();
        $archive->open($this->path);
        $archive->addFromString('last.bin', $last);
        $archive->setCompressionName('last.bin', ZipArchive::CM_STORE);
        $archive->close();
        $whole = (string) file_get_contents($this->path);
        self::assertSame(DocumentOutcome::Done, $this->books()->read($this->path)->outcome);

        file_put_contents($this->path, substr($whole, 0, (int) strpos($whole, $last) + strlen($last)));

        self::assertSame(DocumentOutcome::Damaged, $this->books()->read($this->path)->outcome);
    }

    /** @return iterable<string, array{string}> */
    public static function lostEnds(): iterable
    {
        yield 'behind any file' => ['the last file of the archive'];
        SampleBook::write($path = sys_get_temp_dir() . '/baander-inner-' . bin2hex(random_bytes(8)) . '.epub', ['a.txt' => 'x']);
        yield 'behind an archive in the archive, which has an end of its own' => [(string) file_get_contents($path)];
        unlink($path);
    }

    public function testAnArchiveWithALongCommentIsWhole(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);
        $archive = new ZipArchive();
        $archive->open($this->path);
        $archive->setArchiveComment(str_repeat('x', 65_535));
        $archive->close();

        self::assertSame(DocumentOutcome::Done, $this->books()->read($this->path)->outcome);
    }

    public function testADocumentWhoseDataIsBrokenDamagesTheBookAndAPictureDoesNot(): void
    {
        $text = SampleBook::section('<img src="a.png"/><p>' . str_repeat('Vinden tog til. ', 5_000) . '</p>');
        $this->write(['a.xhtml' => $text, 'a.png' => SampleComic::transparentPage(300, 400)]);
        $archive = (string) file_get_contents($this->path);
        $break = static function (string $name) use ($archive): string {
            $data = (int) strpos($archive, $name) + strlen($name) + 20;

            return substr_replace($archive, "\xFF\xFF\xFF\xFF", $data, 4);
        };

        file_put_contents($this->path, $break('OEBPS/a.png'));
        self::assertSame(DocumentOutcome::Done, $this->books()->read($this->path)->outcome);
        file_put_contents($this->path, $break('OEBPS/a.xhtml'));
        self::assertSame(DocumentOutcome::Damaged, $this->books()->read($this->path)->outcome);
    }

    public function testAListOfNamesWithoutEndIsNotRead(): void
    {
        $archive = new ZipArchive();
        $archive->open($this->path, ZipArchive::CREATE);
        for ($number = 0; $number < 13_000; ++$number) {
            $archive->addFromString(str_pad((string) $number, 1_024, 'n'), '');
        }
        $archive->close();
        unset($archive);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertSame(DocumentOutcome::LimitReached, $this->books()->read($this->path)->outcome);
        self::assertLessThan(10 * 1024 ** 2, memory_get_peak_usage() - $before);
    }

    public function testAProtectedBookSaysWhatItIsAndIsNotPrepared(): void
    {
        $this->write(['a.xhtml' => random_bytes(500)], extra: [
            'META-INF/encryption.xml' => '<encryption><EncryptedData><EncryptionMethod Algorithm="http://www.w3.org/2001/04/xmlenc#aes256-cbc"/><CipherData><CipherReference URI="OEBPS/a.xhtml"/></CipherData></EncryptedData></encryption>',
        ]);

        $contents = $this->books()->read($this->path);

        self::assertSame([DocumentOutcome::Encrypted, SampleBook::TITLE, []], [$contents->outcome, $contents->statement->title, $contents->sections]);
        self::assertSame(DocumentOutcome::Encrypted, $this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => true));
    }

    public function testAnArchiveWithAPasswordIsProtected(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);
        $archive = new ZipArchive();
        $archive->open($this->path);
        $archive->setEncryptionName('OEBPS/a.xhtml', ZipArchive::EM_AES_256, 'secret');
        $archive->close();

        self::assertSame(DocumentOutcome::Encrypted, $this->books()->read($this->path)->outcome);
    }

    public function testTheCallerStopsThePreparation(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);

        self::assertNull($this->books()->prepare($this->path, $this->folder . '/run', static fn(): bool => false));
    }

    /** What the launcher gives to the reader, tried by PHP itself under the same options. */
    public function testTheReaderSeesItsCodeAndItsScratchFolderAlone(): void
    {
        $this->write(['a.xhtml' => SampleBook::section('x')]);
        $command = NativeMediaCommand::bookReader('facts', $this->folder . '/run');
        $probe = 'echo json_encode([(bool) @file_get_contents($argv[1]), (bool) @file_get_contents("/etc/passwd"), (bool) @file_get_contents("/proc/self/environ"),'
            . ' (bool) @file_get_contents($argv[2]), (bool) @stream_socket_client("udp://127.0.0.1:53"), (bool) @proc_open("true", [], $pipes), extension_loaded("swoole"), ini_get("memory_limit"),'
            . ' (bool) @file_put_contents($argv[3] . "/new", "x"), (bool) @file_put_contents(dirname($argv[3]) . "/new", "x")]);';
        $script = $command[3];
        $program = (int) array_search('php', $command, true);
        // As far as the script, whose place the probe takes.
        $options = array_slice($command, $program + 1, (int) array_search($script, array_slice($command, $program), true) - 1);
        $command = [...array_slice($command, 0, $program), '/usr/local/bin/php', ...$options, '-r', $probe, $script, $this->path, $this->folder . '/run'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, NativeMediaCommand::ENVIRONMENT);
        self::assertIsResource($process);

        $answer = stream_get_contents($pipes[1]) ?: stream_get_contents($pipes[2]);
        proc_close($process);

        self::assertSame([true, false, false, false, false, false, false, '256M', true, false], json_decode((string) $answer, true), (string) $answer);
    }

    /**
     * @param array<string, string> $files the first documents are the reading order
     * @param array<string, string> $extra files beside the folder of the book
     */
    private function write(array $files, string $metadata = '', array $extra = [], string $rest = ''): void
    {
        $types = array_map(static fn(string $name): string => match (pathinfo($name, PATHINFO_EXTENSION)) {
            'xhtml' => self::XHTML,
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'css' => 'text/css',
            default => 'application/octet-stream',
        }, array_combine($names = array_map(strval(...), array_keys($files)), $names));
        $spine = array_values(array_filter($names, static fn(string $name): bool => str_ends_with($name, '.xhtml')));
        SampleBook::write($this->path, [
            'OEBPS/book.opf' => SampleBook::package($types, $spine, $metadata, $rest),
            ...array_combine(array_map(static fn(string $name): string => 'OEBPS/' . $name, $names), array_values($files)),
            ...$extra,
        ]);
    }

    /** @return list<string> */
    private static function files(string $folder): array
    {
        $files = array_filter(glob($folder . '/{*,*/*}', GLOB_BRACE) ?: [], is_file(...));
        $names = array_map(static fn(string $file): string => substr($file, strlen($folder) + 1), $files);
        sort($names);

        return $names;
    }

    private function books(): BookArchive
    {
        ProcessExecutor::configureNativeExecution(null);

        return new BookArchive(new class (function (string $reason): void { $this->faults[] = $reason; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $keep)
            {
            }

            #[\Override]
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                ($this->keep)((string) ($context['reason'] ?? $message));
            }
        });
    }
}
