<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\DTO\ReadIssueFile;
use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Transcode\Application\Port\Pdf\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Application\Port\Pdf\PdfPageSize;
use RuntimeException;

/** Reads the pages, the text and the cover of a PDF. A file without a text or a cover stays readable. */
final readonly class IssueFileReader
{
    /** The widest picture the image presets serve. */
    private const int COVER_WIDTH = 1200;

    public function __construct(
        private PdfDocumentPortInterface $documents,
        private CoverFingerprinterInterface $fingerprints,
    ) {
    }

    /**
     * @param string $path absolute and resolved
     *
     * @throws RuntimeException when a program could not be run on the file
     */
    public function read(string $path): ReadIssueFile
    {
        $pages = $this->documents->pages($path);
        if ($pages->outcome !== PdfOutcome::Done) {
            return new ReadIssueFile(match ($pages->outcome) {
                PdfOutcome::Encrypted => CopyCondition::Encrypted,
                PdfOutcome::ConfinementUnavailable => CopyCondition::Unsupported,
                PdfOutcome::Damaged, PdfOutcome::LimitReached => CopyCondition::Damaged,
            });
        }
        $cover = $this->documents->cover($path, self::COVER_WIDTH);
        $jpeg = $cover->outcome === PdfOutcome::Done ? $cover->jpeg : null;
        $fingerprint = $jpeg === null ? null : $this->fingerprints->of($jpeg);
        $text = $this->documents->text($path, count($pages->sizes));

        return new ReadIssueFile(
            condition: CopyCondition::Readable,
            pageSizes: array_map(static fn (PdfPageSize $size): array => [$size->width, $size->height], $pages->sizes),
            texts: $text->pages,
            coverJpeg: $jpeg,
            cover: $fingerprint,
            fullyRead: $fingerprint !== null && $text->outcome === PdfOutcome::Done,
        );
    }
}
