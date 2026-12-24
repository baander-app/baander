<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Shared\Application\Http\PublicOrigins;

/**
 * The origins a page may open the WebSocket from: every public origin of the deployment, or the
 * list the operator configured in its place.
 */
final readonly class WebSocketOriginPolicy
{
    /** @var list<string> */
    private array $allowedOrigins;

    /** @param list<string>|null $allowedOrigins Null takes the public origins; empty denies all. */
    public function __construct(PublicOrigins $publicOrigins, ?array $allowedOrigins = null)
    {
        $this->allowedOrigins = $allowedOrigins ?? $publicOrigins->all;
        foreach ($this->allowedOrigins as $origin) {
            if (!self::isSerializedOrigin($origin)) {
                throw new \InvalidArgumentException('WebSocket allowed origins must be serialized HTTP or HTTPS origins.');
            }
        }
    }

    public function allows(string $origin): bool
    {
        return self::isSerializedOrigin($origin) && in_array($origin, $this->allowedOrigins, true);
    }

    /** @return list<string> */
    public function allowedOrigins(): array
    {
        return $this->allowedOrigins;
    }

    private static function isSerializedOrigin(string $origin): bool
    {
        if ($origin === '' || preg_match('/[\x00-\x20\x7f]/', $origin) === 1) {
            return false;
        }
        $parts = parse_url($origin);

        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            && in_array($parts['scheme'], ['https', 'http'], true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['path']) && !isset($parts['query']) && !isset($parts['fragment'])
            && new PublicOrigins($origin)->primary === $origin;
    }
}
