<?php

declare(strict_types=1);

namespace Baander\HttpClient;

/** Names no address, and keeps no exception of the transport, since either can hold a secret. */
final class DownloadFailedException extends \RuntimeException
{
    public function __construct(
        public readonly DownloadRefusal $reason,
        public readonly ?int $status = null,
    ) {
        parent::__construct(sprintf('The download failed: %s%s.', $reason->value, $status === null ? '' : " {$status}"));
    }
}
