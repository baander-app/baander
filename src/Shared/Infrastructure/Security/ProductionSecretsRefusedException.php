<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use RuntimeException;

/** A production process stops before booting because a required secret is unsafe. */
final class ProductionSecretsRefusedException extends RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(
            'Refusing to boot in production: ' . implode(' ', $problems)
            . ' Set APP_SECRET and STREAM_URL_HMAC_SECRET to private random values of 256 bits (64 hexadecimal characters, or base64 of 32 bytes),'
            . ' AUTH_TOTP_ENCRYPTION_KEY to 32 random bytes, base64-encoded,'
            . ' and each Redis or database password to at least 32 characters.',
        );
    }
}
