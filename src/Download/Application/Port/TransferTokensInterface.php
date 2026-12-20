<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

use App\Download\Domain\Model\OfflineDownload;

/**
 * The capability a download's transfer URL carries: it names the download, its transfer generation
 * and the sign-in session that read the download, and does not expire by time.
 */
interface TransferTokensInterface
{
    /** @param string $chain the refresh token chain of the session that reads the download */
    public function sign(OfflineDownload $download, string $chain): string;

    /** Whether the token is the one sign() gives the download's current transfer generation and the chain. */
    public function verify(OfflineDownload $download, string $chain, string $token): bool;
}
