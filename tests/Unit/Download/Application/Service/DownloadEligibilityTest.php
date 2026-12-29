<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\Service;

use App\Auth\Application\DTO\CurrentUserAuthority;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadPermission;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use PHPUnit\Framework\TestCase;

/**
 * The refusal names the first condition a member fails, in a fixed order: the account, then
 * guest status, then the permission, then the member's own libraries. Each is read afresh.
 */
final class DownloadEligibilityTest extends TestCase
{
    private const string MEMBER = '0193f5a0-0000-7000-8000-000000000001';

    /** @var array<string, CurrentUserAuthority> by user ID; an absent user has no account */
    private array $accounts = [];
    /** @var array<string, true> by user ID */
    private array $guests = [];
    /** @var array<string, bool> the download permission, by user ID; absent means on */
    private array $permissions = [];
    private bool $libraryHoldsTheVideo = true;
    /** @var list<?PublicId> the party each access check named */
    private array $partiesNamed = [];

    protected function setUp(): void
    {
        $this->accounts[self::MEMBER] = new CurrentUserAuthority(['ROLE_USER'], disabled: false);
    }

    public function testAMemberIsEligibleThroughTheirOwnLibrariesWithoutAParty(): void
    {
        self::assertNull($this->refusal());
        self::assertSame([null], $this->partiesNamed);
    }

    public function testADisabledOrUnknownAccountIsRefusedBeforeAnythingElse(): void
    {
        $this->accounts[self::MEMBER] = new CurrentUserAuthority(['ROLE_USER'], disabled: true);
        $this->guests[self::MEMBER] = true;
        $this->permissions[self::MEMBER] = false;
        $this->libraryHoldsTheVideo = false;

        $disabled = $this->refusal();
        unset($this->accounts[self::MEMBER]);
        $unknown = $this->refusal();

        self::assertSame(DownloadRefusal::AccountDisabled, $disabled);
        self::assertSame(DownloadRefusal::AccountDisabled, $unknown);
    }

    public function testAGuestIsRefusedWhateverTheirPermissionAndLibraries(): void
    {
        $this->guests[self::MEMBER] = true;

        $withEverythingElseInPlace = $this->refusal();
        $this->permissions[self::MEMBER] = false;
        $this->libraryHoldsTheVideo = false;
        $withNothingElseInPlace = $this->refusal();

        self::assertSame(DownloadRefusal::GuestAccount, $withEverythingElseInPlace);
        self::assertSame(DownloadRefusal::GuestAccount, $withNothingElseInPlace);
    }

    public function testThePermissionIsReadAtEveryQuestion(): void
    {
        $this->permissions[self::MEMBER] = false;
        $whileOff = $this->refusal();
        $this->permissions[self::MEMBER] = true;
        $onceOnAgain = $this->refusal();

        self::assertSame(DownloadRefusal::DownloadsDisabled, $whileOff);
        self::assertNull($onceOnAgain);
    }

    public function testAVideoTheMembersLibrariesDoNotHoldIsRefused(): void
    {
        $this->libraryHoldsTheVideo = false;

        self::assertSame(DownloadRefusal::MediaUnavailable, $this->refusal());
    }

    private function refusal(): ?DownloadRefusal
    {
        return $this->eligibility()->refusal(Uuid::fromString(self::MEMBER), new PublicId());
    }

    private function eligibility(): DownloadEligibility
    {
        $authorities = $this->createStub(CurrentUserAuthorityReader::class);
        $authorities->method('read')->willReturnCallback(fn (Uuid $user): ?CurrentUserAuthority => $this->accounts[$user->toString()] ?? null);
        $guests = $this->createStub(GuestAccountsInterface::class);
        $guests->method('isGuest')->willReturnCallback(fn (Uuid $user): bool => isset($this->guests[$user->toString()]));
        $settings = $this->createStub(UserSettingsContractInterface::class);
        $settings->method('setting')->willReturnCallback($this->permission(...));
        $access = $this->createStub(PlaybackMediaAccessInterface::class);
        $access->method('assertVideoAccess')->willReturnCallback($this->checkAccess(...));

        return new DownloadEligibility(new DownloadPermission($authorities, $guests, $settings), $access, $this->createStub(VideoPortInterface::class));
    }

    private function permission(string $user, string $key): UserSettingView
    {
        self::assertSame(DownloadSettingDefinitions::ALLOWED, $key);
        $value = $this->permissions[$user] ?? true;

        return new UserSettingView($key, 'May download', 'boolean', [], false, $value, true, $value, true, 'user');
    }

    private function checkAccess(Uuid $owner, PublicId $video, ?PublicId $party = null): void
    {
        $this->partiesNamed[] = $party;
        if (!$this->libraryHoldsTheVideo) {
            throw new PlaybackMediaUnavailable();
        }
    }
}
