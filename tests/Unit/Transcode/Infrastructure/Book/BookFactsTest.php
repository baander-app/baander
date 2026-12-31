<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book;

use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\Book\Answers;
use App\Transcode\Infrastructure\Book\BookFacts;
use App\Transcode\Infrastructure\Book\Reader\BookReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/** What a book could write that had taken the reader over. */
final class BookFactsTest extends TestCase
{
    private const string SECTION = '{"text":1,"blocks":1,"linear":true,"size":null,"side":null}' . "\nx\0\0\0\0";

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-facts-' . bin2hex(random_bytes(8));
        mkdir($this->folder);
        $this->write(BookReader::BOOK, "{\"title\":\"Fyret\"}\n");
        $this->write(BookReader::CHAPTERS, "null\n{\"title\":\"Hav\",\"depth\":0,\"place\":[1,0]}\n");
        $this->write(BookReader::SECTIONS, self::SECTION);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function testAnHonestAnswerIsTaken(): void
    {
        $contents = BookFacts::read(DocumentOutcome::Done, $this->folder);

        self::assertSame(['Fyret', 'Hav', 'x', [0]], [$contents->statement->title, $contents->chapters[0]->title, $contents->sections[0]->text, $contents->sections[0]->blocks]);
    }

    /** @param callable(): string $contents */
    #[DataProvider('dishonest')]
    public function testAnAnswerThatNoBookCanHaveIsRefusedBeforeItFillsTheMemory(string $file, callable $contents): void
    {
        $this->write($file, $contents());
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            BookFacts::read(DocumentOutcome::Done, $this->folder);
            self::fail('The answer was taken.');
        } catch (RuntimeException $refusal) {
            self::assertSame(Answers::refusal()->getMessage(), $refusal->getMessage());
        }
        self::assertLessThan(60 * 1024 ** 2, memory_get_peak_usage() - $before);
    }

    /** @return iterable<string, array{string, callable(): string}> */
    public static function dishonest(): iterable
    {
        $lists = static fn(): string => '[' . rtrim(str_repeat('[1],', 4 * 1024 ** 2), ',') . "]\n";
        yield 'a statement of lists' => [BookReader::BOOK, $lists];
        yield 'two statements' => [BookReader::BOOK, static fn(): string => "{}\n{}\n"];
        yield 'a statement of another shape' => [BookReader::BOOK, static fn(): string => "{\"title\":[]}\n"];
        yield 'no statement' => [BookReader::BOOK, static fn(): string => "7\n"];
        yield 'a chapter of lists' => [BookReader::CHAPTERS, static fn(): string => "null\n" . $lists()];
        yield 'chapters without end' => [BookReader::CHAPTERS, static fn(): string => "null\n" . str_repeat("{\"title\":\"\",\"depth\":0,\"place\":null}\n", 10_001)];
        yield 'titles without end' => [BookReader::CHAPTERS, static fn(): string => "null\n" . str_repeat('{"title":"' . str_repeat('x', 16_000) . "\",\"depth\":0,\"place\":null}\n", 1_000)];
        yield 'a line without an end' => [BookReader::CHAPTERS, static fn(): string => 'null'];
        yield 'a section of lists' => [BookReader::SECTIONS, $lists];
        yield 'a text that is not there' => [BookReader::SECTIONS, static fn(): string => str_replace('"text":1', '"text":33000000', self::SECTION)];
        yield 'a text without end' => [BookReader::SECTIONS, static fn(): string => str_replace('"text":1', '"text":33554433', self::SECTION)];
        yield 'a text of less than nothing' => [BookReader::SECTIONS, static fn(): string => str_replace('"text":1', '"text":-1', self::SECTION)];
        yield 'a text that is none' => [BookReader::SECTIONS, static fn(): string => str_replace("\nx", "\n\xFF", self::SECTION)];
        yield 'more blocks than a book has' => [BookReader::SECTIONS, static fn(): string => str_replace('"blocks":1', '"blocks":500001', self::SECTION)];
        yield 'sections without end' => [BookReader::SECTIONS, static fn(): string => str_repeat(self::SECTION, 10_001)];
    }

    private function write(string $file, string $contents): void
    {
        file_put_contents($this->folder . '/' . $file, $contents);
    }
}
