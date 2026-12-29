<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Pdf;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Application\Port\Pdf\PdfPageSize;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function testAFailedProgramAnswersWithItsReason(PdfOutcome $expected, int $exitCode, string $error): void
    {
        $this->answer($exitCode, '', $error);

        $pages = new PopplerDocument()->pages('/media/Sample Weekly 52.pdf');

        self::assertSame($expected, $pages->outcome);
        self::assertSame([], $pages->sizes);
    }

    /** @return iterable<string, array{PdfOutcome, int, string}> */
    public static function failures(): iterable
    {
        yield 'no catalog' => [PdfOutcome::Damaged, 1, "Syntax Error: Couldn't find trailer dictionary\nSyntax Error: Couldn't read xref table\n"];
        yield 'no page' => [PdfOutcome::Damaged, 99, "Command Line Error: Wrong page range given: the first page (1) can not be after the last page (0).\n"];
        yield 'a crash' => [PdfOutcome::Damaged, 128 + SIGSEGV, ''];
        yield 'a password' => [PdfOutcome::Encrypted, 1, "Command Line Error: Incorrect password\n"];
        yield 'a rights manager' => [PdfOutcome::Encrypted, 1, "Syntax Error: Couldn't find the 'EBX_HANDLER' security handler\n"];
        yield 'too large a file written' => [PdfOutcome::LimitReached, 128 + SIGXFSZ, ''];
        yield 'too much output or time' => [PdfOutcome::LimitReached, 128 + SIGKILL, 'Native execution deadline exceeded.'];
        yield 'an uncaught allocation failure' => [PdfOutcome::LimitReached, 128 + SIGABRT, "terminate called after throwing an instance of 'std::bad_alloc'\n  what():  std::bad_alloc\n"];
        yield 'an allocation failure that the program outlives' => [PdfOutcome::LimitReached, 0, "Syntax Error (75): Unknown operator 'x'\nOut of memory\n"];
        yield 'a kernel without Landlock' => [PdfOutcome::ConfinementUnavailable, 1, "Confined media command failed: Landlock ABI 3 or newer is required: Function not implemented\n"];
        yield 'a kernel without syscall filters' => [PdfOutcome::ConfinementUnavailable, 1, "Confined media command failed: the syscall filter could not be installed: Invalid argument\n"];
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

        self::assertSame(PdfOutcome::Done, $pages->outcome);
        self::assertEquals([new PdfPageSize(595.276, 841.89), new PdfPageSize(421.0, 560.0)], $pages->sizes);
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

            self::assertSame(PdfOutcome::LimitReached, $outcome);
            self::assertSame([8 => $folder . '/page-08.jpg'], $drawn);
        } finally {
            new Filesystem()->remove($folder);
        }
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
