<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel;

abstract class AbstractWebSocketController
{
    /**
     * Runs the upgrade of a connection: its authentication, the answer and onOpen(). The client may close
     * meanwhile, and onClose() then runs while $upgrade waits; a controller that must not see them in that
     * order keeps the close back until $upgrade has ended.
     *
     * @param \Closure(): void $upgrade
     */
    public function onHandshake(int $fd, \Closure $upgrade): void
    {
        $upgrade();
    }

    /**
     * @param string $userId the authenticated user
     * @param string $accessTokenId the access token the handshake presented; revoking it closes the connection
     * @param list<string>|null $scopes the scopes the access token is limited to, or null when it acts with the user's full authority
     */
    abstract public function onOpen(int $fd, string $userId, string $accessTokenId, ?array $scopes): void;

    abstract public function onMessage(int $fd, string $data): void;

    abstract public function onClose(int $fd): void;
}
