<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model\OAuth\ValueObject;

/**
 * The JWK key types (`kty`) a signature is verified with: RFC 7518 section 6.1 names `EC`
 * and `RSA`, RFC 8037 section 2 names `OKP`.
 *
 * This is the one list of them. An administrator registers a client key only of a type
 * listed here, and the signature verifier converts a key through a `match` over these
 * cases that names every one, so a case added here without a conversion fails static
 * analysis.
 */
enum JwkKeyType: string
{
    case Ec = 'EC';
    case Okp = 'OKP';
    case Rsa = 'RSA';

    /** The types as a sentence names them: `EC, OKP or RSA`. */
    public static function listed(): string
    {
        $types = array_column(self::cases(), 'value');
        $last = array_pop($types);

        return implode(', ', $types) . ' or ' . $last;
    }
}
