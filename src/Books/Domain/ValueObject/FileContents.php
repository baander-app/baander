<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

use App\Shared\Domain\Model\Uuid;

/** What the import found in a file. Only a readable one has a layout with sections. */
final readonly class FileContents
{
    /**
     * @param BookFacts $stated     what the file says of itself
     * @param ?string   $identifier that the file states; publishers keep it for corrected texts, so it joins no files
     * @param ?string   $textDigest names the text, see BookText::digest(); null when it is too short to tell a book by
     * @param ?string   $numbering  names the count of its places, see BookText::numbering(); null unless it is readable
     * @param int       $rules      the version of the rules by which the text was read
     */
    public function __construct(
        public BookCondition $condition,
        public BookFacts $stated = new BookFacts(),
        public ?string $identifier = null,
        public BookLayout $layout = new BookLayout(),
        public ?string $textDigest = null,
        public ?string $numbering = null,
        public int $rules = 0,
        public ?Uuid $coverImageId = null,
    ) {
    }

    /** Whether another import of the same file would find nothing new. */
    public function isComplete(int $rules): bool
    {
        return $this->condition === BookCondition::Readable && $this->rules === $rules;
    }

    public function hasTextOf(self $other): bool
    {
        return $this->textDigest !== null && $this->textDigest === $other->textDigest;
    }
}
