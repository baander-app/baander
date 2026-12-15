<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use RuntimeException;

/**
 * The credential ID an assertion names, in the form passkeys are stored under: unpadded
 * base64url. The assertion may spell it in base64 or base64url, padded or not; a spelling
 * that does not re-encode to the same characters is refused.
 */
final class PasskeyCredentialId
{
    /**
     * @param array<string, mixed> $response the JSON from navigator.credentials.get()
     *
     * @throws RuntimeException when the assertion names no credential ID or a malformed one
     */
    public static function ofAssertion(array $response): string
    {
        $rawId = $response['rawId'] ?? $response['id'] ?? null;
        if (!is_string($rawId) || $rawId === '' || strlen($rawId) > 2048
            || preg_match('~\A[A-Za-z0-9+/_-]+={0,2}\z~D', $rawId) !== 1
        ) {
            throw new RuntimeException('Invalid credential identifier.');
        }
        $decoded = base64_decode(strtr($rawId, '-_', '+/'), true);
        if ($decoded === false || $decoded === '') {
            throw new RuntimeException('Invalid credential identifier.');
        }
        $base64 = base64_encode($decoded);
        $canonical = rtrim(strtr($base64, '+/', '-_'), '=');
        if ($canonical !== rtrim(strtr($rawId, '+/', '-_'), '=')) {
            throw new RuntimeException('Invalid credential identifier.');
        }

        return $canonical;
    }
}
