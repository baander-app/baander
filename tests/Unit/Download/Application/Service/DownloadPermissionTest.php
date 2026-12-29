<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\Service;

use App\Auth\Application\DTO\CurrentUserAuthority;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Download\Application\Service\DownloadPermission;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadPermissionTest extends TestCase
{
    #[DataProvider('accounts')]
    public function testOnlyAnEnabledMemberWithThePermissionMayDownload(bool $expected, bool $known, bool $disabled, bool $guest, bool $setting): void
    {
        $permission = new DownloadPermission(
            self::createConfiguredStub(CurrentUserAuthorityReader::class, ['read' => $known ? new CurrentUserAuthority(['ROLE_USER'], disabled: $disabled) : null]),
            self::createConfiguredStub(GuestAccountsInterface::class, ['isGuest' => $guest]),
            self::createConfiguredStub(UserSettingsContractInterface::class, [
                'setting' => new UserSettingView('download.allowed', 'May download', 'boolean', [], false, $setting, true, $setting, true, 'user'),
            ]),
        );

        self::assertSame($expected, $permission->allows(Uuid::generate()));
    }

    /** @return iterable<string, array{bool, bool, bool, bool, bool}> */
    public static function accounts(): iterable
    {
        yield 'a member' => [true, true, false, false, true];
        yield 'an account that is gone' => [false, false, false, false, true];
        yield 'a disabled account' => [false, true, true, false, true];
        yield 'a guest' => [false, true, false, true, true];
        yield 'a member whose downloads are off' => [false, true, false, false, false];
    }
}
