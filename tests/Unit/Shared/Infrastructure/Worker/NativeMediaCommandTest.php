<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeMediaCommandTest extends TestCase
{
    private const string LAUNCHER = NativeMediaCommand::CONFINEMENT_LAUNCHER;

    public function testABareMediaCommandRunsTheFixedExecutable(): void
    {
        self::assertSame(['/usr/bin/ffmpeg', '-version'], NativeMediaCommand::admit(['ffmpeg', '-version']));
        self::assertSame(
            ['/usr/bin/ffprobe', '-i', '/media/bluray rips/Heat -f dvdvideo.mkv'],
            NativeMediaCommand::admit(['/usr/bin/ffprobe', '-i', '/media/bluray rips/Heat -f dvdvideo.mkv']),
        );
        self::assertSame(
            ['/usr/bin/ffprobe', '-i', '/media/Heat,bluray:remux.mkv'],
            NativeMediaCommand::admit(['ffprobe', '-i', '/media/Heat,bluray:remux.mkv']),
        );
    }

    public function testAConfinedMediaCommandRunsTheFixedExecutableInsideTheLauncher(): void
    {
        self::assertSame(
            [self::LAUNCHER, 'confine', '--read', '/media/Heat/VIDEO_TS', '--write', '/cache/heat', '--',
                '/usr/bin/ffmpeg', '-f', 'dvdvideo', '-title', '2', '-i', '/media/Heat/VIDEO_TS', '/cache/heat/manifest.mpd'],
            NativeMediaCommand::admit([self::LAUNCHER, 'confine', '--read', '/media/Heat/VIDEO_TS', '--write', '/cache/heat', '--',
                'ffmpeg', '-f', 'dvdvideo', '-title', '2', '-i', '/media/Heat/VIDEO_TS', '/cache/heat/manifest.mpd']),
        );
    }

    public function testAComicIsUnpackedAndItsPagesAreDrawnUnderTheRulesForDocuments(): void
    {
        $unpack = [self::LAUNCHER, 'confine', '--read', '/media/Sample Tales 1.cbz', '--write', '/scratch/pages', '--', 'baander-comic', 'extract', '/media/Sample Tales 1.cbz', '/scratch/pages', '0', '1-8'];
        $draw = [self::LAUNCHER, 'confine', '--document', '--read', '/scratch/pages/1', '--write', '/scratch/pages', '--', 'ffmpeg', '-i', '/scratch/pages/1', '/scratch/pages/page-1.jpg'];

        self::assertSame(array_replace($unpack, [7 => '/usr/bin/baander-comic']), NativeMediaCommand::admit($unpack));
        self::assertSame(array_replace($draw, [8 => '/usr/bin/ffmpeg']), NativeMediaCommand::admit($draw));
        self::assertSame([true, true], array_map(NativeMediaCommand::readsDocument(...), [$unpack, $draw]));
        self::assertFalse(NativeMediaCommand::readsDocument([self::LAUNCHER, 'confine', '--read', '/media/Film', '--', 'ffmpeg', '-i', '/media/Film']));
    }

    public function testPhpReadsABookWithItsScriptAndItsClassesAndNothingElse(): void
    {
        $command = NativeMediaCommand::bookReader('facts', '/scratch/book');

        self::assertSame(array_replace($command, [array_search('php', $command, true) => '/usr/local/bin/php']), NativeMediaCommand::admit($command));
        self::assertTrue(NativeMediaCommand::readsDocument($command));
        self::assertFalse(NativeMediaCommand::readsDocument(['/usr/local/bin/php', '-r', 'echo 1;']), 'A local helper is no program for a document.');
        $reads = array_filter($command, static fn(int $index): bool => $index > 0 && $command[$index - 1] === '--read', ARRAY_FILTER_USE_KEY);
        $names = array_map(basename(...), $reads);
        self::assertSame(['book-reader.php', 'Book'], array_values($names));
    }

    /** @param \Closure(non-empty-list<string>): non-empty-list<string> $change */
    #[DataProvider('otherUsesOfPhp')]
    public function testPhpRunsNothingElse(\Closure $change): void
    {
        $this->expectException(NativeExecutionException::class);

        NativeMediaCommand::admit($change(NativeMediaCommand::bookReader('facts', '/scratch/book')));
    }

    /** @return iterable<string, array{\Closure(non-empty-list<string>): non-empty-list<string>}> */
    public static function otherUsesOfPhp(): iterable
    {
        yield 'unconfined' => [static fn(array $command): array => array_slice($command, (int) array_search('php', $command, true))];
        yield 'unconfined by its path' => [static fn(array $command): array => ['/usr/local/bin/php', ...array_slice($command, (int) array_search('php', $command, true) + 1)]];
        yield 'another script' => [static fn(array $command): array => ['/usr/local/bin/php', '-r', 'echo 1;']];
        yield 'under the rules for documents' => [static fn(array $command): array => [$command[0], 'confine', '--document', ...array_slice($command, 2)]];
        yield 'other code' => [static fn(array $command): array => [...array_slice($command, 0, -3), '-r', 'x', '/scratch/book']];
        yield 'another option' => [static fn(array $command): array => array_map(static fn(string $argument): string => $argument === '-n' ? '-a' : $argument, $command)];
        yield 'another folder to read' => [static fn(array $command): array => array_replace($command, [3 => '/etc'])];
        yield 'a folder to write that the reader does not get' => [static fn(array $command): array => array_replace($command, [7 => '/media'])];
        yield 'a scratch folder without a root' => [static fn(array $command): array => NativeMediaCommand::bookReader('facts', 'book')];
    }

    public function testAPdfProgramRunsInsideTheLauncherWithOneDocumentAndOneFolder(): void
    {
        self::assertSame(
            [self::LAUNCHER, 'confine', '--read', '/media/Sample Weekly 52.pdf', '--write', '/scratch/pages', '--',
                '/usr/bin/pdftoppm', '-jpeg', '/media/Sample Weekly 52.pdf', '/scratch/pages/page'],
            NativeMediaCommand::admit([self::LAUNCHER, 'confine', '--read', '/media/Sample Weekly 52.pdf', '--write', '/scratch/pages', '--',
                'pdftoppm', '-jpeg', '/media/Sample Weekly 52.pdf', '/scratch/pages/page']),
        );
    }

    public function testTesseractReadsAPictureInItsScratchFolder(): void
    {
        self::assertSame(
            [self::LAUNCHER, 'confine', '--read', '/scratch/pages/page.pgm', '--write', '/scratch/pages', '--',
                '/usr/bin/tesseract', '/scratch/pages/page.pgm', '/scratch/pages/words', 'tsv'],
            NativeMediaCommand::admit([self::LAUNCHER, 'confine', '--read', '/scratch/pages/page.pgm', '--write', '/scratch/pages', '--',
                'tesseract', '/scratch/pages/page.pgm', '/scratch/pages/words', 'tsv']),
        );
    }

    /** @param non-empty-list<string> $argv */
    #[DataProvider('refusedCommands')]
    public function testOtherCommandsAreRefusedWithCertainty(array $argv): void
    {
        try {
            NativeMediaCommand::admit($argv);
            self::fail('The command was admitted.');
        } catch (NativeExecutionException $error) {
            self::assertFalse($error->uncertain);
        }
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function refusedCommands(): iterable
    {
        $read = ['--read', '/media/Heat/VIDEO_TS'];
        yield 'another executable' => [['/bin/sh', '-c', 'exit 0']];
        yield 'an unconfined DVD title' => [['ffprobe', '-f', 'dvdvideo', '-title', '1', '-i', '/media/Heat/VIDEO_TS']];
        yield 'an unconfined Blu-ray playlist' => [['ffmpeg', '-playlist', '800', '-i', 'bluray:/media/Heat', '-f', 'null', '-']];
        yield 'a positional Blu-ray input' => [['ffprobe', 'bluray:/media/Heat']];
        yield 'a nested Blu-ray URL' => [['ffprobe', '-i', 'subfile,,start,0,end,0,,:bluray:/media/Heat']];
        yield 'a DVD menu runtime' => [[self::LAUNCHER, 'dvd', '/media', 'Heat/VIDEO_TS']];
        yield 'a Blu-ray menu runtime' => [[self::LAUNCHER, 'bluray', '/media', 'Heat', '/scratch/menu']];
        yield 'another confined program' => [[self::LAUNCHER, 'confine', ...$read, '--', '/bin/sh', '-c', 'exit 0']];
        yield 'no confined program' => [[self::LAUNCHER, 'confine', ...$read, '--']];
        yield 'no read path' => [[self::LAUNCHER, 'confine', '--write', '/cache/heat', '--', 'ffprobe', '-version']];
        yield 'a relative read path' => [[self::LAUNCHER, 'confine', '--read', 'media/Heat', '--', 'ffprobe', '-version']];
        yield 'a relative write path' => [[self::LAUNCHER, 'confine', ...$read, '--write', 'cache', '--', 'ffprobe', '-version']];
        yield 'another option' => [[self::LAUNCHER, 'confine', ...$read, '--exec', '/usr/bin/sh', '--', 'ffprobe', '-version']];
        yield 'no separator' => [[self::LAUNCHER, 'confine', ...$read, 'ffprobe', '-version']];
        $document = ['--read', '/media/Sample Weekly 52.pdf'];
        $scratch = ['--write', '/scratch/pages'];
        yield 'an unconfined archive' => [['baander-comic', 'list', '/media/Sample Tales 1.cbz', '/scratch/pages/entries']];
        yield 'a picture of a page with a second file' => [[self::LAUNCHER, 'confine', '--document', '--read', '/scratch/pages/1', '--read', '/scratch/pages/2', ...$scratch, '--', 'ffmpeg', '-i', '/scratch/pages/1']];
        yield 'a picture of a page without a folder' => [[self::LAUNCHER, 'confine', '--document', '--read', '/scratch/pages/1', '--', 'ffprobe', '/scratch/pages/1']];
        yield 'the document mode in another place' => [[self::LAUNCHER, 'confine', '--read', '/scratch/pages/1', '--document', ...$scratch, '--', 'ffmpeg', '-i', '/scratch/pages/1']];
        yield 'an unconfined page count' => [['pdfinfo', '/media/Sample Weekly 52.pdf']];
        yield 'an unconfined text extraction' => [['/usr/bin/pdftotext', '/media/Sample Weekly 52.pdf', '/scratch/pages/text']];
        yield 'unconfined page pictures' => [['pdftoppm', '-jpeg', '/media/Sample Weekly 52.pdf', '/scratch/pages/page']];
        yield 'an unconfined recognition' => [['tesseract', '/scratch/pages/page.pgm', '/scratch/pages/words', 'tsv']];
        yield 'a PDF program from another folder' => [[self::LAUNCHER, 'confine', ...$document, ...$scratch, '--', '/usr/local/bin/pdfinfo', '-v']];
        yield 'a PDF program with a second document' => [[self::LAUNCHER, 'confine', ...$document, '--read', '/media/Sample Weekly 51.pdf', ...$scratch, '--', 'pdfinfo', '-v']];
        yield 'a PDF program with a second folder' => [[self::LAUNCHER, 'confine', ...$document, ...$scratch, '--write', '/cache', '--', 'pdfinfo', '-v']];
        yield 'a PDF program without a scratch folder' => [[self::LAUNCHER, 'confine', ...$document, '--', 'pdfinfo', '-v']];
        yield 'more read paths than the launcher takes' => [[self::LAUNCHER, 'confine', ...array_merge(...array_fill(0, 9, $read)), '--', 'ffprobe', '-version']];
    }
}
