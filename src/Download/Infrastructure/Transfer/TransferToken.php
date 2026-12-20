<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Transfer;

use App\Download\Application\Port\TransferTokensInterface;
use App\Download\Domain\Model\OfflineDownload;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * HMAC-SHA256 under the stream URL secret over `download:<public id>:<transfer generation>:<chain>`.
 * A stream signature signs a path, which starts with `/`, so the prefix keeps the two apart, and
 * rotating the secret revokes every transfer URL with every stream URL.
 */
#[AsAlias(TransferTokensInterface::class)]
final readonly class TransferToken implements TransferTokensInterface
{
    public function __construct(
        #[Autowire(env: 'STREAM_URL_HMAC_SECRET')]
        private string $secret,
    ) {
    }

    public function sign(OfflineDownload $download, string $chain): string
    {
        $state = $download->getState();

        return hash_hmac('sha256', sprintf('download:%s:%d:%s', $state->publicId->toString(), $state->transferGeneration, $chain), $this->secret);
    }

    public function verify(OfflineDownload $download, string $chain, string $token): bool
    {
        return hash_equals($this->sign($download, $chain), $token);
    }
}
