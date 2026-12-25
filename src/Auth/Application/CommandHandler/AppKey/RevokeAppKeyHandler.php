<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\AppKey;

use App\Auth\Application\Command\AppKey\RevokeAppKeyCommand;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RevokeAppKeyHandler
{
    public function __construct(private AppKeyRepositoryInterface $keys)
    {
    }

    #[AsMessageHandler]
    public function __invoke(RevokeAppKeyCommand $command): bool
    {
        return $this->keys->delete($command->userId, $command->keyId);
    }
}
