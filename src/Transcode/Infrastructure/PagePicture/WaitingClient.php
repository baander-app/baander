<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Shared\Infrastructure\Swoole\ConnectionOfRequest;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use Symfony\Component\HttpFoundation\RequestStack;

/** The client of the current request, as the web server sees its connection. */
final readonly class WaitingClient
{
    public function __construct(private RequestStack $requests, private HttpServer $server)
    {
    }

    /**
     * Whether the connection is closed. A reverse proxy closes its own one when a client gives a request up, also
     * where the client sent it over HTTP/2 and keeps its connection.
     */
    public function hasLeft(): bool
    {
        $connection = ConnectionOfRequest::numberOf($this->requests->getMainRequest());

        return $connection !== null && !$this->server->getServer()->exist($connection);
    }
}
