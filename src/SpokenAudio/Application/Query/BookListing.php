<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;

/** Which books a member lists, and in which order. */
final readonly class BookListing
{
    /**
     * @param SearchOptions $options the words to find and the page
     * @param ?string       $author  in any spelling
     * @param ?string       $series  in any spelling
     */
    public function __construct(
        public SearchOptions $options,
        public BookOrder $order = BookOrder::Title,
        public ?PublicId $library = null,
        public ?string $author = null,
        public ?string $series = null,
    ) {}
}
