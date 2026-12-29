<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\Service;

use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Application\Service\IssueFileReader;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\CoverFingerprint;
use App\Transcode\Application\Port\Pdf\PdfCover;
use App\Transcode\Application\Port\Pdf\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Application\Port\Pdf\PdfPages;
use App\Transcode\Application\Port\Pdf\PdfPageSize;
use App\Transcode\Application\Port\Pdf\PdfText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IssueFileReaderTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testAFileStaysReadableAndIsFullyReadOnlyWithItsTextAndCover(PdfOutcome $cover, PdfOutcome $text, bool $fullyRead): void
    {
        $documents = $this->createStub(PdfDocumentPortInterface::class);
        $documents->method('pages')->willReturn(new PdfPages(PdfOutcome::Done, [new PdfPageSize(595.0, 842.0)]));
        $documents->method('cover')->willReturn($cover === PdfOutcome::Done ? new PdfCover($cover, 'a picture') : new PdfCover($cover));
        $documents->method('text')->willReturn($text === PdfOutcome::Done ? new PdfText($text, ['the text']) : new PdfText($text));
        $fingerprints = $this->createStub(CoverFingerprinterInterface::class);
        $brightness = range(1, CoverFingerprint::COLUMNS * CoverFingerprint::ROWS);
        $fingerprints->method('of')->willReturn(CoverFingerprint::fromBrightness($brightness));

        $read = new IssueFileReader($documents, $fingerprints)->read('/library/Sample.pdf');

        self::assertSame(CopyCondition::Readable, $read->condition);
        self::assertSame($fullyRead, $read->fullyRead);
        self::assertSame($text === PdfOutcome::Done, $read->hasText());
        self::assertSame($cover === PdfOutcome::Done, $read->cover !== null);
    }

    /** @return iterable<string, array{PdfOutcome, PdfOutcome, bool}> */
    public static function outcomes(): iterable
    {
        yield 'both' => [PdfOutcome::Done, PdfOutcome::Done, true];
        yield 'no cover' => [PdfOutcome::LimitReached, PdfOutcome::Done, false];
        yield 'no text' => [PdfOutcome::Done, PdfOutcome::LimitReached, false];
    }
}
