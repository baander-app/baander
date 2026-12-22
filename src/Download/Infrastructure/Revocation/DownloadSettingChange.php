<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Revocation;

use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Shared\Application\Port\UserSettingChangeParticipantInterface;
use App\Shared\Domain\Model\Uuid;

/** Only the download permission decides whether existing downloads may stay on the server. */
final readonly class DownloadSettingChange implements UserSettingChangeParticipantInterface
{
    public function __construct(
        private DownloadRevocation $revocation,
    ) {
    }

    public function userSettingChanged(Uuid $userId, string $key, bool|int|string|null $value): void
    {
        if ($key === DownloadSettingDefinitions::ALLOWED) {
            $this->revocation->withdrawIneligible($userId);
        }
    }
}
