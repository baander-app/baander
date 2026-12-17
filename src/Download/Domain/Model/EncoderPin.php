<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/** The encoder and FFmpeg build that prepare a download, pinned at its first claim. */
final readonly class EncoderPin
{
    /** @throws InvalidArgumentException when either is blank */
    public function __construct(
        public string $encoder,
        public string $build,
    ) {
        if (trim($encoder) === '' || trim($build) === '') {
            throw new InvalidArgumentException('An encoder pin names the encoder and the FFmpeg build.');
        }
    }

    /** @param array<string, mixed> $stored */
    public static function fromArray(array $stored): self
    {
        return new self((string) $stored['encoder'], (string) $stored['build']);
    }

    /** @return array{encoder: string, build: string} */
    public function toArray(): array
    {
        return ['encoder' => $this->encoder, 'build' => $this->build];
    }
}
