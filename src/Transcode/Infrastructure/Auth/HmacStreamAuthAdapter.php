<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Auth;

use App\Shared\Application\Http\PublicOrigins;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * HMAC-SHA256 signed URL adapter for stream segment delivery.
 *
 * Generates and validates time-limited signed URLs using HMAC-SHA256.
 * Signature payload: "{path}:{expiresAt}[:{clientIp}]". A URL whose expiry lies more
 * than 24 hours ahead is refused.
 * Supports optional IP binding for enhanced security.
 *
 * A URL carries the origin PublicOrigins::forRequest() gives the current request, or the primary
 * origin without one. The signature does not cover the origin, so it holds on every origin the
 * deployment answers on. Without PublicOrigins a URL is its path.
 */
final readonly class HmacStreamAuthAdapter implements StreamAuthPortInterface
{
    /** The longest a signed URL stays valid: 24 hours. */
    public const int MAX_LIFETIME_SECONDS = 86400;

    public function __construct(
        private string $hmacSecret,
        private ?PublicOrigins $origins = null,
        private RequestStack $requests = new RequestStack(),
    ) {
    }

    public function signUrl(string $path, int $expiresInSeconds = 86400): array
    {
        return $this->signUrlUntil($path, time() + $expiresInSeconds);
    }

    public function signUrlUntil(string $path, int $expiresAt): array
    {
        $payload = $this->buildPayload($path, $expiresAt);
        $signature = $this->computeSignature($payload);

        $separator = str_contains($path, '?') ? '&' : '?';

        return [
            'url' => sprintf('%s%s%ssig=%s&exp=%d', $this->origin(), $path, $separator, $signature, $expiresAt),
            'sig' => $signature,
            'exp' => $expiresAt,
        ];
    }

    public function validateUrl(string $path, string $signature, int $expiresAt, ?string $clientIp = null): bool
    {
        // Check expiry first (cheapest check). A URL may be valid for at most the longest
        // lifetime the signing endpoint issues, so a leaked secret cannot mint long-lived URLs.
        $now = time();
        if ($expiresAt < $now || $expiresAt > $now + self::MAX_LIFETIME_SECONDS) {
            return false;
        }

        // Verify signature with timing-safe comparison
        $payload = $this->buildPayload($path, $expiresAt, $clientIp);
        $expected = $this->computeSignature($payload);

        return hash_equals($expected, $signature);
    }

    private function origin(): string
    {
        $request = $this->requests->getCurrentRequest();

        return ($request === null ? $this->origins?->primary : $this->origins?->forRequest($request)) ?? '';
    }

    private function buildPayload(string $path, int $expiresAt, ?string $clientIp = null): string
    {
        $payload = $path . ':' . $expiresAt;

        if ($clientIp !== null) {
            $payload .= ':' . $clientIp;
        }

        return $payload;
    }

    private function computeSignature(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->hmacSecret);
    }
}
