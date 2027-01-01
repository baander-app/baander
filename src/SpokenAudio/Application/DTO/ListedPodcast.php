<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

/** An entry of a list of podcasts that another program wrote. */
final readonly class ListedPodcast
{
    /**
     * @param string $name    what a person knows it by; it holds no address
     * @param string $address as the list has it, which can be none
     */
    public function __construct(
        public string $name,
        #[\SensitiveParameter]
        public string $address,
    ) {}
}
