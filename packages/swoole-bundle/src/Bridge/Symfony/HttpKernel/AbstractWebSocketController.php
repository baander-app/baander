<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel;

abstract class AbstractWebSocketController
{
    /**
     * @param string $userId the authenticated user
     * @param string $accessTokenId the access token the handshake presented; revoking it closes the connection
     * @param list<string>|null $scopes the scopes the access token is limited to, or null when it acts with the user's full authority
     */
    abstract public function onOpen(int $fd, string $userId, string $accessTokenId, ?array $scopes): void;

    abstract public function onMessage(int $fd, string $data): void;

    abstract public function onClose(int $fd): void;
}
