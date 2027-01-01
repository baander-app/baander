<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** An episode as its feed lists it. */
final readonly class FeedEntry
{
    /**
     * @param EpisodeFacts $facts   with a title; the date is missing when the feed states none that can be
     * @param string       $address of the audio file, which can hold the key of a subscriber
     * @param ?int         $size    in bytes, as the feed states it
     * @param ?int         $length  in milliseconds, as the feed states it
     */
    public function __construct(
        public EpisodeFacts $facts,
        #[\SensitiveParameter]
        public string $address,
        public ?string $type = null,
        public ?int $size = null,
        public ?int $length = null,
    ) {}

    public function saying(EpisodeFacts $facts): self
    {
        return clone($this, ['facts' => $facts]);
    }

    /** What the episode is known by within its show: the ID that the feed gives it, or else its file. */
    public function key(): string
    {
        return hash('sha256', $this->facts->guid ?? $this->address);
    }
}
