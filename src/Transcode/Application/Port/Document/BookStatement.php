<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What the package of a book says about it: valid UTF-8 without NUL, unchecked otherwise. */
#[Exclude]
final readonly class BookStatement
{
    /**
     * @param list<array{name: string, sort: ?string}> $authors     the creators with the role of an author, or without a role
     * @param string|null                              $number      the position in the series, such as "2" or "1.5"
     * @param string|null                              $language    a language tag, such as `da` or `en-GB`
     * @param string|null                              $description plain text
     * @param string|null                              $identifier  the package's unique identifier
     */
    public function __construct(
        public ?string $title = null,
        public array $authors = [],
        public ?string $series = null,
        public ?string $number = null,
        public ?string $language = null,
        public ?int $year = null,
        public ?string $publisher = null,
        public ?string $description = null,
        public ?string $identifier = null,
        public bool $rightToLeft = false,
    ) {
    }
}
