<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/** An assertion from one of the user's passkeys, answering the step-up options issued to that user. */
final readonly class PasskeyStepUp implements StepUpProof
{
    /** @param array<string, mixed> $response the JSON from navigator.credentials.get() */
    public function __construct(
        public string $challengeKey,
        public array $response,
    ) {
    }
}
