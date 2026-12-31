<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Pdf;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfPageWords;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class PopplerDocumentTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    #[DataProvider('failures')]
    public function testAFailedProgramAnswersWithItsReason(DocumentOutcome $expected, int $exitCode, string $error): void
    {
        $this->answer($exitCode, '', $error);

        $pages = new PopplerDocument()->pages('/media/Sample Weekly 52.pdf');

        self::assertSame($expected, $pages->outcome);
        self::assertSame([], $pages->sizes);
    }

    /** @return iterable<string, array{DocumentOutcome, int, string}> */
    public static function failures(): iterable
    {
        yield 'no catalog' => [DocumentOutcome::Damaged, 1, "Syntax Error: Couldn't find trailer dictionary\nSyntax Error: Couldn't read xref table\n"];
        yield 'no page' => [DocumentOutcome::Damaged, 99, "Command Line Error: Wrong page range given: the first page (1) can not be after the last page (0).\n"];
        yield 'a crash' => [DocumentOutcome::Damaged, 128 + SIGSEGV, ''];
        yield 'a password' => [DocumentOutcome::Encrypted, 1, "Command Line Error: Incorrect password\n"];
        yield 'a rights manager' => [DocumentOutcome::Encrypted, 1, "Syntax Error: Couldn't find the 'EBX_HANDLER' security handler\n"];
        yield 'too large a file written' => [DocumentOutcome::LimitReached, 128 + SIGXFSZ, ''];
        yield 'too much output or time' => [DocumentOutcome::LimitReached, 128 + SIGKILL, 'Native execution deadline exceeded.'];
        yield 'an uncaught allocation failure' => [DocumentOutcome::LimitReached, 128 + SIGABRT, "terminate called after throwing an instance of 'std::bad_alloc'\n  what():  std::bad_alloc\n"];
        yield 'an allocation failure that the program outlives' => [DocumentOutcome::LimitReached, 0, "Syntax Error (75): Unknown operator 'x'\nOut of memory\n"];
        yield 'a kernel without Landlock' => [DocumentOutcome::ConfinementUnavailable, 1, "Confined media command failed: Landlock ABI 3 or newer is required: Function not implemented\n"];
        yield 'a kernel without syscall filters' => [DocumentOutcome::ConfinementUnavailable, 1, "Confined media command failed: the syscall filter could not be installed: Invalid argument\n"];
    }

    #[DataProvider('faultsOfTheServer')]
    public function testAFaultOfTheServerIsNoAnswerAboutTheDocument(string $error): void
    {
        $this->answer(1, '', $error);

        $this->expectException(RuntimeException::class);
        new PopplerDocument()->pages('/media/Sample Weekly 52.pdf');
    }

    /** @return iterable<string, array{string}> */
    public static function faultsOfTheServer(): iterable
    {
        yield 'a program that is not installed' => ["Confined media command failed: /usr/bin/pdfinfo could not be executed: No such file or directory\n"];
        yield 'a file that has gone' => ["Confined media command failed: a read path is not a canonical regular file: No such file or directory\n"];
        yield 'a full scratch folder' => ["Internal Error: Output file write error --- out of disk space?\n"];
    }

    public function testATitleCannotForgeAPageAndACountedPageThatIsMissingIsNone(): void
    {
        $this->answer(0, <<<'REPORT'
            Title:           Sample
            Pages:           9
            Page    1 size:  1 x 1 pts
            Page    1 rot:   0
            Pages:           3
            Encrypted:       no
            Page    1 size:  595.276 x 841.89 pts (A4)
            Page    1 rot:   0
            Page    2 size:  560 x 421 pts
            Page    2 rot:   270
            Page    3 size:  0 x 0 pts
            Page    3 rot:   0
            File size:       1227 bytes

            REPORT, '');

        $pages = new PopplerDocument()->pages('/media/Sample Weekly 52.pdf');

        self::assertSame(DocumentOutcome::Done, $pages->outcome);
        self::assertEquals([new PageSize(595.276, 841.89), new PageSize(421.0, 560.0)], $pages->sizes);
    }

    public function testAKilledRunHandsOverTheCompletePicturesOnly(): void
    {
        $folder = sys_get_temp_dir() . '/baander-poppler-unit-' . bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        try {
            imagejpeg(imagecreatetruecolor(1600, 100), $folder . '/page-08.jpg');
            $picture = (string) file_get_contents($folder . '/page-08.jpg');
            file_put_contents($folder . '/page-09.jpg', substr($picture, 0, -100));
            $this->answer(128 + SIGKILL, '', 'Native execution deadline exceeded.');
            $drawn = [];

            $outcome = new PopplerDocument()->draw('/media/Sample Weekly 52.pdf', 8, 16, 1600, $folder, static function (array $pages) use (&$drawn): bool {
                $drawn += $pages;

                return true;
            });

            self::assertSame(DocumentOutcome::LimitReached, $outcome);
            self::assertSame([8 => $folder . '/page-08.jpg'], $drawn);
        } finally {
            new Filesystem()->remove($folder);
        }
    }

    public function testADocumentWithTooManyPagesReachesTheLimit(): void
    {
        $list = array_map(static fn (int $page): string => "Page {$page} size: 595 x 842 pts (A4)\nPage {$page} rot: 0\n", range(1, 10_001)) |> implode(...);
        $this->answer(0, "\nPages: 10001\n" . $list, '');

        $pages = new PopplerDocument()->pages('/media/Sample Weekly 52.pdf');

        self::assertSame([DocumentOutcome::LimitReached, 0], [$pages->outcome, count($pages->sizes)]);
    }

    public function testTextWithoutEndStopsAtItsSize(): void
    {
        $runs = 0;
        $this->writeText(str_repeat(str_repeat('a', 45_000) . "\n\f", 100), $runs);

        $text = new PopplerDocument()->text('/media/Sample Weekly 52.pdf', 300);

        self::assertSame([DocumentOutcome::LimitReached, 0], [$text->outcome, count($text->pages)]);
        self::assertSame(2, $runs, 'The second run passes 8 MiB.');
    }

    public function testTextThatTakesTooLongStopsBeforeTheNextRun(): void
    {
        $runs = 0;
        $this->writeText(str_repeat("a\n\f", 100), $runs);

        self::assertSame(DocumentOutcome::LimitReached, new PopplerDocument(textSeconds: 0)->text('/media/Sample Weekly 52.pdf', 300)->outcome);
        self::assertSame(1, $runs);
        self::assertSame(DocumentOutcome::Done, new PopplerDocument(textSeconds: 0)->text('/media/Sample Weekly 52.pdf', 100)->outcome, 'Complete text is kept.');
    }

    public function testAProgramThatFloodsItsScratchFolderIsStopped(): void
    {
        $folder = '';
        $looks = 0;
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $command) use (&$folder): NativeExecutionHandle {
            $folder = $command[array_search('--write', $command, true) + 1];

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        });
        $client->method('inspect')->willReturnCallback(static function () use (&$folder, &$looks): array {
            if (++$looks <= 17) {
                // Each file stays below the launcher's limit for one.
                $file = fopen($folder . '/other-' . $looks, 'xb');
                ftruncate($file, 16 * 1024 ** 2);
                fclose($file);

                return ['state' => 'running'];
            }

            return ['state' => 'exited', 'exitCode' => 0, 'stdout' => "\nPages: 1\nPage 1 size: 595 x 842 pts\nPage 1 rot: 0\n", 'stderr' => ''];
        });
        $client->expects(self::once())->method('signal')->with(self::anything(), 'stop');
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        self::assertSame(DocumentOutcome::LimitReached, new PopplerDocument()->pages('/media/Sample Weekly 52.pdf')->outcome);
        self::assertDirectoryDoesNotExist($folder);
    }

    public function testOnlyTheNamesOfTheExpectedPicturesAreLookedFor(): void
    {
        $folder = sys_get_temp_dir() . '/baander-poppler-unit-' . bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        try {
            foreach (['page-7.jpg', 'page-00008.jpg', 'page-09.jpg', 'page-000010.jpg', 'page-11.jpg', 'page-8.jpg.jpg'] as $name) {
                imagejpeg(imagecreatetruecolor(1600, 100), $folder . '/' . $name);
            }
            $this->answer(0, '', '');
            $drawn = [];

            new PopplerDocument()->draw('/media/Sample Weekly 52.pdf', 8, 10, 1600, $folder, static function (array $pages) use (&$drawn): bool {
                $drawn += $pages;

                return true;
            });

            self::assertSame([8 => $folder . '/page-00008.jpg', 9 => $folder . '/page-09.jpg'], $drawn);
        } finally {
            new Filesystem()->remove($folder);
        }
    }

    #[TestWith([1, 'Error opening data file /usr/share/tesseract-ocr/5/tessdata/dan.traineddata', DocumentOutcome::LimitReached])]
    #[TestWith([128 + SIGSEGV, '', DocumentOutcome::LimitReached])]
    #[TestWith([1, 'Confined media command failed: the syscall filter could not be installed: Invalid argument', DocumentOutcome::ConfinementUnavailable])]
    public function testAFailureOfTheRecognitionIsNoDamageOfThePage(int $exitCode, string $error, DocumentOutcome $expected): void
    {
        $answers = [
            'pdfinfo' => ['exitCode' => 0, 'stdout' => "\nPages: 1\nPage 1 size: 595 x 842 pts\nPage 1 rot: 0\n", 'stderr' => ''],
            'pdftoppm' => ['exitCode' => 0, 'stdout' => '', 'stderr' => ''],
            'tesseract' => ['exitCode' => $exitCode, 'stdout' => '', 'stderr' => $error],
        ];
        $program = '';
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $command) use (&$program): NativeExecutionHandle {
            $program = $command[array_search('--', $command, true) + 1];
            if ($program === 'pdftoppm') {
                file_put_contents(array_last($command) . '.pgm', "P5\n1653 2339\n255\n");
            }

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        });
        $client->method('inspect')->willReturnCallback(static function () use (&$program, $answers): array {
            return ['state' => 'exited'] + $answers[$program];
        });
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        self::assertEquals(new PdfPageWords($expected), new PopplerDocument()->recognize('/media/Sample Weekly 52.pdf', 1));
    }

    /** Lets every run of pdftotext write the text. */
    private function writeText(string $text, int &$runs): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $command) use ($text, &$runs): NativeExecutionHandle {
            file_put_contents(array_last($command), $text);
            ++$runs;

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => '', 'stderr' => '']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }

    private function answer(int $exitCode, string $output, string $error): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('a', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => $exitCode, 'stdout' => $output, 'stderr' => $error]);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }
}
