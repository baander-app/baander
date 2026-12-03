<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Swoole;

use App\Auth\Application\Port\AccessTokenSigningKeyInterface;
use Closure;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Refuses to start the web server without a usable access token signing key.
 *
 * Implements Bootable: boot() runs once in the server master, before the server starts and
 * forks its workers. It builds the configured signing key, which checks its key material as
 * it is built, so a missing or short secret file stops the start with a message naming the
 * file instead of failing the first request that needs a token. No other process builds the
 * key: a worker or a console command runs without the file.
 */
final class AccessTokenSigningKeyStartupCheck implements Bootable
{
    /** @param Closure(): AccessTokenSigningKeyInterface $signingKey */
    public function __construct(
        #[AutowireServiceClosure(AccessTokenSigningKeyInterface::class)]
        private readonly Closure $signingKey,
    ) {
    }

    public function boot(array $runtimeConfiguration = []): void
    {
        ($this->signingKey)();
    }
}
