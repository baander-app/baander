<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Books\UnpackedBook;
use App\Transcode\Infrastructure\Book\Reader\BookReader;
use App\Transcode\Infrastructure\Book\Reader\Output;
use App\Transcode\Infrastructure\Book\Reader\UnreadableBookException;
use App\Transcode\Infrastructure\Book\ReaderOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    protected function setUp(): void
    {
        stream_wrapper_register('full', FullDisk::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister('full');
    }

    public function testAFileThatTakesAPartOnlyIsNotTheFaultOfTheBook(): void
    {
        Output::write('full://disk/a', str_repeat('x', FullDisk::BYTES));

        $this->expectExceptionObject(new UnreadableBookException(ReaderOutcome::NoSpace, 'a file could not be written: '));
        Output::write('full://disk/b', str_repeat('x', FullDisk::BYTES + 1));
    }

    /** A file that is in the way stands for every reason why one cannot be written. */
    #[DataProvider('files')]
    public function testNoFileOfTheReaderIsMissingWithoutAWord(string $task, string $file): void
    {
        $book = new UnpackedBook([
            'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => 'application/xhtml+xml', 'a.css' => 'text/css', 'a.svg' => 'image/svg+xml'], ['a.xhtml']),
            'OEBPS/a.xhtml' => SampleBook::section('<img src="a.svg"/>', '<link rel="stylesheet" href="a.css"/>'),
            'OEBPS/a.css' => 'p{color:red}',
            'OEBPS/a.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ]);
        mkdir($book->folder . '/' . $file);
        try {
            BookReader::run($task, $book->folder);
            self::fail('The file was not written.');
        } catch (UnreadableBookException $end) {
            self::assertSame(ReaderOutcome::NoSpace, $end->outcome);
        } finally {
            $book->remove();
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function files(): iterable
    {
        foreach ([BookReader::BOOK, BookReader::SECTIONS, BookReader::CHAPTERS] as $file) {
            yield $file => [BookReader::FACTS, $file];
        }
        yield BookReader::COVERS => [BookReader::COVER, BookReader::COVERS];
        foreach (['prepared/1.xhtml', 'prepared/s/1.css', 'prepared/r/1.svg', BookReader::RESOURCES] as $file) {
            yield $file => [BookReader::PREPARE, $file];
        }
    }
}
