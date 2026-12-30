<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\Passage;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * What a member marked on a page, with an optional note: the page itself with a bookmark, or a passage of
 * it with a highlight. It belongs to the issue and not to one of its files. A shorter file can leave it
 * on a page that the issue no longer has.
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
        public ?Passage $passage,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /** What a member sends, without control characters other than tabs and line breaks; null when nothing is left to read. */
    public static function plain(string $written): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $written);
        $text = mb_trim((string) preg_replace('/[^\P{Cc}\t\n]+/u', '', $text));

        return $text === '' ? null : $text;
    }
}
