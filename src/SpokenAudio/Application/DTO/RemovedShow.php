<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** What of a removed show is still to go once its transaction is committed. */
final readonly class RemovedShow
{
    /**
     * @param list<string> $paths  of the files that the server held
     * @param list<Uuid>   $images that the show and its episodes showed
     */
    public function __construct(
        public array $paths,
        public array $images,
    ) {}
}
