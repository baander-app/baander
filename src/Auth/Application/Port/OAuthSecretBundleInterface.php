<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\Exception\OAuthSecretBundleVersionUnsupported;

/**
 * A private directory that stages the access token signing key of one mode, with the
 * configuration lines that select it. Preparing one replaces no active file and changes no
 * token data.
 */
interface OAuthSecretBundleInterface
{
    /** Prepare a new bundle that tags access tokens with HMAC-SHA-256 under a new secret. */
    public function prepareHmac(string $directory): void;

    /** Prepare a new bundle that signs access tokens with a new RSA key pair of this size. */
    public function prepareRsa(string $directory, int $keySize): void;

    /**
     * Require a complete, private bundle whose key material, hashes and configuration agree.
     *
     * @throws OAuthSecretBundleVersionUnsupported when the manifest has another version
     */
    public function validate(string $directory): void;
}
