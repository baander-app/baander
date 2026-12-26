<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model\OAuth\ValueObject;

/**
 * What is wrong with a refused proof when the person at the device or the server's administrator can mend it.
 * A client gets the value as the `reason` of the answer. Any other defect of a proof is the client's own.
 */
enum DpopProofFault: string
{
    /** The `iat` claim lies outside the clock skew: the device's clock or the server's is wrong. */
    case WrongTime = 'dpop_wrong_time';

    /** The `htu` claim names no public origin of the server followed by the request's path. */
    case ForeignAddress = 'dpop_foreign_address';
}
