<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\SectionText;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What the programs read from a file, before any of it is stored. */
#[Exclude]
final readonly class ReadBook
{
    /** @param list<SectionText> $sections none unless the file is readable */
    public function __construct(
        public BookCondition $condition,
        public BookFacts $stated = new BookFacts(),
        public ?string $identifier = null,
        public BookLayout $layout = new BookLayout(),
        public array $sections = [],
        public ?string $coverJpeg = null,
    ) {
    }
}
