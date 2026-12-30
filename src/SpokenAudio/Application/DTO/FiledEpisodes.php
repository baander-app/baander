<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** What a transaction did with the files of a show. */
final readonly class FiledEpisodes
{
    /**
     * @param list<Uuid>   $shows        those whose episodes changed
     * @param list<Uuid>   $formerCovers images that an episode or a show does not show any more
     * @param bool         $held         whether a delete with files holds the library, and nothing was written
     * @param list<string> $unread       files that have to be read first because no stored episode has their contents any more; then nothing was written
     */
    public function __construct(
        public array $shows = [],
        public array $formerCovers = [],
        public bool $held = false,
        public array $unread = [],
    ) {}
}
