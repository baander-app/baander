<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\DTO\ReadIssueFile;
use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\ValueObject\DocumentFormat;
use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use RuntimeException;

/**
 * Reads the pages, the text and the cover of a PDF, or the pages and the cover of a comic and what it says of
 * itself. The first bytes decide which it is, because a resolved path can have another extension than the link that
 * the scan found. A file without a text or a cover stays readable.
 */
final readonly class IssueFileReader
{
    /** The widest picture the image presets serve. */
    private const int COVER_WIDTH = 1200;

    public function __construct(
        private PdfDocumentPortInterface $documents,
        private ComicArchivePortInterface $comics,
        private CoverFingerprinterInterface $fingerprints,
        private ComicInfoReader $info,
    ) {
    }

    /**
     * @param string $path absolute and resolved
     *
     * @throws RuntimeException when the file cannot be opened or a program could not be run on it
     */
    public function read(string $path): ReadIssueFile
    {
        $file = OpenedFile::at($path) ?? throw new RuntimeException('The file cannot be opened.');

        return match (DocumentFormat::ofHead($file->head(DocumentFormat::HEAD_BYTES))) {
            DocumentFormat::Pdf => $this->document($path),
            DocumentFormat::Archive => $this->comic($path),
            null => new ReadIssueFile(CopyCondition::Damaged),
        };
    }

    private function document(string $path): ReadIssueFile
    {
        $pages = $this->documents->pages($path);
        if ($pages->outcome !== DocumentOutcome::Done) {
            return self::unreadable($pages->outcome);
        }
        $cover = $this->documents->cover($path, self::COVER_WIDTH);
        $text = $this->documents->text($path, count($pages->sizes));

        return $this->readable($pages->sizes, $cover, $text->pages, isTextRead: $text->outcome === DocumentOutcome::Done);
    }

    private function comic(string $path): ReadIssueFile
    {
        $pages = $this->comics->read($path);
        if ($pages->outcome !== DocumentOutcome::Done || $pages->sizes === []) {
            return self::unreadable($pages->outcome);
        }

        return $this->readable(
            $pages->sizes,
            $this->comics->cover($path, self::COVER_WIDTH),
            stated: $pages->info === null ? null : $this->info->read($pages->info),
        );
    }

    /**
     * @param list<PageSize> $sizes
     * @param list<string>   $texts
     */
    private function readable(array $sizes, DocumentCover $cover, array $texts = [], bool $isTextRead = true, ?StatedIssue $stated = null): ReadIssueFile
    {
        $jpeg = $cover->outcome === DocumentOutcome::Done ? $cover->jpeg : null;
        $fingerprint = $jpeg === null ? null : $this->fingerprints->of($jpeg);

        return new ReadIssueFile(
            condition: CopyCondition::Readable,
            pageSizes: array_map(static fn (PageSize $size): array => [$size->width, $size->height], $sizes),
            texts: $texts,
            coverJpeg: $jpeg,
            cover: $fingerprint,
            fullyRead: $fingerprint !== null && $isTextRead,
            stated: $stated,
        );
    }

    /** An archive that was read to its end and holds no page is as good as damaged. */
    private static function unreadable(DocumentOutcome $outcome): ReadIssueFile
    {
        return new ReadIssueFile(match ($outcome) {
            DocumentOutcome::Encrypted => CopyCondition::Encrypted,
            DocumentOutcome::ConfinementUnavailable => CopyCondition::Unsupported,
            DocumentOutcome::Damaged, DocumentOutcome::LimitReached, DocumentOutcome::Done => CopyCondition::Damaged,
        });
    }
}
