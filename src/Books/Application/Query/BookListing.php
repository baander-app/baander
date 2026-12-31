<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Which books are listed, and in which order. */
#[Exclude]
final readonly class BookListing
{
    /**
     * @param SearchOptions $options   the words to find and the page
     * @param ?string       $author    in any spelling
     * @param ?string       $series    in any spelling
     * @param bool          $lovedOnly only those that the member loves
     */
    public function __construct(
        public SearchOptions $options,
        public BookOrder $order = BookOrder::Title,
        public ?PublicId $library = null,
        public ?string $author = null,
        public ?string $series = null,
        public bool $lovedOnly = false,
    ) {
    }
}
