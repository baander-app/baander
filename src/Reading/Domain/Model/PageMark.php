<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * A member's own bookmark of a page, with an optional note. It belongs to the issue and not to one of
 * its files. A shorter file can leave it on a page that the issue no longer has.
 */
final readonly class PageMark
{
    /** Holds for what a member sends. Joined issues keep all of their marks, and joined notes all of their text. */
    public const int MAX_PER_ISSUE = 2000;

    /** In characters. */
    public const int MAX_NOTE_LENGTH = 2000;

    public function __construct(
        public PublicId $publicId,
        public int $page,
        public ?string $note,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /** The note without control characters other than tabs and line breaks; null when nothing is left to read. */
    public static function noteOf(string $written): ?string
    {
        $note = str_replace(["\r\n", "\r"], "\n", $written);
        $note = mb_trim((string) preg_replace('/[^\P{Cc}\t\n]+/u', '', $note));

        return $note === '' ? null : $note;
    }
}
