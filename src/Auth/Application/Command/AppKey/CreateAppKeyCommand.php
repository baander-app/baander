<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\AppKey;

use App\Auth\Application\DTO\StepUpProof;
use App\Shared\Domain\Model\Uuid;

/** Makes an app key for the signed-in member, confirmed by a step-up proof; the handler returns the key. */
final readonly class CreateAppKeyCommand
{
    public const int NAME_LENGTH = 255;

    public function __construct(
        public Uuid $userId,
        public string $name,
        public StepUpProof $stepUp,
    ) {
    }
}
