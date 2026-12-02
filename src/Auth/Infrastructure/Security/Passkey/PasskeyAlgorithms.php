<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Passkey;

use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\ECDSA\ES384;
use Cose\Algorithm\Signature\ECDSA\ES512;
use Cose\Algorithm\Signature\EdDSA\Ed25519;
use Cose\Algorithm\Signature\RSA\PS256;
use Cose\Algorithm\Signature\RSA\RS256;
use Cose\Algorithm\Signature\RSA\RS384;
use Cose\Algorithm\Signature\RSA\RS512;

/**
 * The COSE signature algorithms a passkey can be verified with, each under the identifier
 * its verifier declares. This is the one list of them: PasskeyService builds its algorithm
 * manager from it, and PasskeyAlgorithmsPass checks `auth.passkey.algorithms` against it.
 */
final class PasskeyAlgorithms
{
    /** Class names, not instances: constructing Ed25519 needs the sodium extension, and listing it must not. */
    private const array VERIFIERS = [
        ES256::ID => ES256::class,
        ES384::ID => ES384::class,
        ES512::ID => ES512::class,
        RS256::ID => RS256::class,
        RS384::ID => RS384::class,
        RS512::ID => RS512::class,
        PS256::ID => PS256::class,
        Ed25519::ID => Ed25519::class,
    ];

    /** @return list<int> Every identifier that has a verifier */
    public static function identifiers(): array
    {
        return array_keys(self::VERIFIERS);
    }

    /**
     * A manager holding the verifier of each identifier, in the order given. An identifier
     * without a verifier is left out.
     *
     * @param array<array-key, mixed> $identifiers
     */
    public static function manager(array $identifiers): Manager
    {
        $manager = Manager::create();
        foreach ($identifiers as $identifier) {
            if (is_int($identifier) && isset(self::VERIFIERS[$identifier])) {
                $manager->add(self::VERIFIERS[$identifier]::create());
            }
        }

        return $manager;
    }
}
