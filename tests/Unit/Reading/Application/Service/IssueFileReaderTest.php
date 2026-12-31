<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\Service;

use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Application\Service\ComicInfoReader;
use App\Reading\Application\Service\IssueFileReader;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\CoverFingerprint;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\ComicPages;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentPages;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\PdfText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IssueFileReaderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-issue-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    #[DataProvider('outcomes')]
    public function testAPdfStaysReadableAndIsFullyReadOnlyWithItsTextAndCover(DocumentOutcome $cover, DocumentOutcome $text, bool $fullyRead): void
    {
        file_put_contents($this->path, "%PDF-1.7\n");
        $documents = $this->createStub(PdfDocumentPortInterface::class);
        $documents->method('pages')->willReturn(new DocumentPages(DocumentOutcome::Done, [new PageSize(595.0, 842.0)]));
        $documents->method('cover')->willReturn(self::cover($cover));
        $documents->method('text')->willReturn($text === DocumentOutcome::Done ? new PdfText($text, ['the text']) : new PdfText($text));

        $read = $this->reader($documents, $this->createStub(ComicArchivePortInterface::class))->read($this->path);

        self::assertSame(CopyCondition::Readable, $read->condition);
        self::assertSame($fullyRead, $read->fullyRead);
        self::assertSame($text === DocumentOutcome::Done, $read->hasText());
        self::assertSame($cover === DocumentOutcome::Done, $read->cover !== null);
    }

    /** @return iterable<string, array{DocumentOutcome, DocumentOutcome, bool}> */
    public static function outcomes(): iterable
    {
        yield 'both' => [DocumentOutcome::Done, DocumentOutcome::Done, true];
        yield 'no cover' => [DocumentOutcome::LimitReached, DocumentOutcome::Done, false];
        yield 'no text' => [DocumentOutcome::Done, DocumentOutcome::LimitReached, false];
    }

    public function testAnArchiveIsAComicWithoutWordsThatSaysWhatItIs(): void
    {
        file_put_contents($this->path, "PK\x03\x04");
        $comics = $this->createStub(ComicArchivePortInterface::class);
        $comics->method('read')->willReturn(new ComicPages(
            DocumentOutcome::Done,
            [new PageSize(1988.0, 3056.0), new PageSize(0.0, 0.0)],
            '<ComicInfo><Series>Sample Tales</Series><Number>12</Number></ComicInfo>',
        ));
        $comics->method('cover')->willReturn(self::cover(DocumentOutcome::Done));

        $read = $this->reader($this->noDocuments(), $comics)->read($this->path);

        self::assertSame(CopyCondition::Readable, $read->condition);
        self::assertSame([[1988.0, 3056.0], [0.0, 0.0]], $read->pageSizes);
        self::assertFalse($read->hasText());
        self::assertTrue($read->fullyRead);
        self::assertSame('a picture', $read->coverJpeg);
        self::assertEquals(new StatedIssue(series: 'Sample Tales', number: '12'), $read->stated);
    }

    public function testAComicWhoseFirstPageCannotBeDrawnStaysReadable(): void
    {
        file_put_contents($this->path, "Rar!\x1A\x07\x01\x00");
        $comics = $this->createStub(ComicArchivePortInterface::class);
        $comics->method('read')->willReturn(new ComicPages(DocumentOutcome::Done, [new PageSize(1988.0, 3056.0)], 'no XML'));
        $comics->method('cover')->willReturn(self::cover(DocumentOutcome::Damaged));

        $read = $this->reader($this->noDocuments(), $comics)->read($this->path);

        self::assertSame(CopyCondition::Readable, $read->condition);
        self::assertFalse($read->fullyRead);
        self::assertNull($read->stated);
    }

    #[DataProvider('unreadable')]
    public function testAComicThatCannotBeReadSaysWhy(DocumentOutcome $outcome, CopyCondition $condition): void
    {
        file_put_contents($this->path, "7z\xBC\xAF\x27\x1C");
        $comics = $this->createStub(ComicArchivePortInterface::class);
        $comics->method('read')->willReturn(new ComicPages($outcome));

        self::assertSame($condition, $this->reader($this->noDocuments(), $comics)->read($this->path)->condition);
    }

    /** @return iterable<string, array{DocumentOutcome, CopyCondition}> */
    public static function unreadable(): iterable
    {
        yield 'damaged' => [DocumentOutcome::Damaged, CopyCondition::Damaged];
        yield 'without a page' => [DocumentOutcome::Done, CopyCondition::Damaged];
        yield 'too large' => [DocumentOutcome::LimitReached, CopyCondition::Damaged];
        yield 'with a password' => [DocumentOutcome::Encrypted, CopyCondition::Encrypted];
        yield 'on a server without confinement' => [DocumentOutcome::ConfinementUnavailable, CopyCondition::Unsupported];
    }

    public function testAFileThatIsNeitherIsDamagedAndOneThatIsGoneIsNoIssue(): void
    {
        file_put_contents($this->path, 'plain text');
        $reader = $this->reader($this->noDocuments(), $this->createStub(ComicArchivePortInterface::class));
        self::assertSame(CopyCondition::Damaged, $reader->read($this->path)->condition);

        unlink($this->path);
        $this->expectException(RuntimeException::class);
        $reader->read($this->path);
    }

    private function reader(PdfDocumentPortInterface $documents, ComicArchivePortInterface $comics): IssueFileReader
    {
        $fingerprints = $this->createStub(CoverFingerprinterInterface::class);
        $brightness = range(1, CoverFingerprint::COLUMNS * CoverFingerprint::ROWS);
        $fingerprints->method('of')->willReturn(CoverFingerprint::fromBrightness($brightness));

        return new IssueFileReader($documents, $comics, $fingerprints, new ComicInfoReader());
    }

    private function noDocuments(): PdfDocumentPortInterface
    {
        $documents = $this->createMock(PdfDocumentPortInterface::class);
        $documents->expects(self::never())->method(self::anything());

        return $documents;
    }

    private static function cover(DocumentOutcome $outcome): DocumentCover
    {
        return $outcome === DocumentOutcome::Done ? new DocumentCover($outcome, 'a picture') : new DocumentCover($outcome);
    }
}
