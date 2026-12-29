<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Port\DownloadPermissionInterface;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DownloadPermissionInterface::class)]
final readonly class DownloadPermission implements DownloadPermissionInterface
{
    public function __construct(
        private CurrentUserAuthorityReader $authorities,
        private GuestAccountsInterface $guests,
        private UserSettingsContractInterface $settings,
    ) {
    }

    #[\Override]
    public function allows(Uuid $member): bool
    {
        return $this->refusal($member) === null;
    }

    /** Null when the account may download. */
    public function refusal(Uuid $member): ?DownloadRefusal
    {
        $authority = $this->authorities->read($member);

        return match (true) {
            $authority === null || $authority->disabled => DownloadRefusal::AccountDisabled,
            $this->guests->isGuest($member) => DownloadRefusal::GuestAccount,
            $this->settings->setting($member->toString(), DownloadSettingDefinitions::ALLOWED)->value !== true => DownloadRefusal::DownloadsDisabled,
            default => null,
        };
    }
}
