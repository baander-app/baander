<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** A podcast of a list that could not be added. */
final readonly class RefusedPodcast
{
    /**
     * @param ?string $address null for one that the server does not ask, which can hold a password
     * @param string  $reason  the word of a refusal, as in the translations of its sentences
     */
    public function __construct(
        public string $name,
        #[\SensitiveParameter]
        public ?string $address,
        public string $reason,
    ) {}
}
