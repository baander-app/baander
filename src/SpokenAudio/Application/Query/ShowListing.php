<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;

/** Which shows a member lists, and in which order. */
final readonly class ShowListing
{
    /** @param SearchOptions $options the words to find and the page */
    public function __construct(
        public SearchOptions $options,
        public ShowOrder $order = ShowOrder::Title,
        public ?PublicId $library = null,
    ) {}
}
