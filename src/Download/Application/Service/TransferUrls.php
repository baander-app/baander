<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\SignInSessionsInterface;
use App\Download\Application\Port\TransferTokensInterface;
use App\Download\Domain\Model\OfflineDownload;
use Closure;

/**
 * The transfer URL a member's session reads with a download that holds its file. It names the
 * session's refresh token chain, so it works for as long as that session lives, the file stays
 * and the transfer generation holds; a session that renews its access token keeps its URLs.
 */
final readonly class TransferUrls
{
    public function __construct(
        private SignInSessionsInterface $sessions,
        private TransferTokensInterface $tokens,
    ) {
    }

    /**
     * The URLs of one request. The session is read once, at the first download that holds its file;
     * the closure answers null while a download holds no file, or when the request was not made
     * with a sign-in session's access token.
     *
     * @return Closure(OfflineDownload): ?string
     */
    public function forRequest(): Closure
    {
        $chain = false;

        return function (OfflineDownload $download) use (&$chain): ?string {
            if (!$download->getDownloadState()->holdsFile()) {
                return null;
            }
            if ($chain === false) {
                $chain = $this->sessions->currentChain();
            }

            return $chain === null ? null : sprintf(
                '/api/downloads/%s/file?%s',
                $download->getPublicId()->toString(),
                http_build_query(['chain' => $chain, 'token' => $this->tokens->sign($download, $chain)]),
            );
        };
    }
}
