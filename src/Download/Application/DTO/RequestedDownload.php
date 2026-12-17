<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\OfflineDownload;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The download a request or a retry answers with, and whether the request created it. */
#[Exclude]
final readonly class RequestedDownload
{
    public function __construct(
        public OfflineDownload $download,
        public bool $created,
    ) {
    }
}
