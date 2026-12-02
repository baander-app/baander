<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\Port\AcceptedSigningAlgorithmsInterface;

/** Reports each verifier's own list, so what is published cannot differ from what is accepted. */
final readonly class AcceptedSigningAlgorithms implements AcceptedSigningAlgorithmsInterface
{
    public function forDpopProofs(): array
    {
        return DpopProofValidator::SUPPORTED_ALGORITHMS;
    }

    public function forClientAssertions(): array
    {
        return ClientAssertionVerifier::SUPPORTED_ALGORITHMS;
    }
}
