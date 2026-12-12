<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\Service;

use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use PHPUnit\Framework\TestCase;

/**
 * Hosting follows each user's "May host parties" setting, read afresh on every question; a
 * guest account never hosts.
 */
final class HostingEligibilityTest extends TestCase
{
    public function testANewUserMayHost(): void
    {
        self::assertTrue((new PartySettings())->hosting()->mayHost(Uuid::v4()));
    }

    public function testAUserWhosePermissionASuperAdminTurnedOffMayNotHostAndOthersStillMay(): void
    {
        $settings = new PartySettings();
        $hosting = $settings->hosting();
        $withdrawn = Uuid::v4();

        $settings->setForUser($withdrawn, PartySettingDefinitions::MAY_HOST, false);

        self::assertFalse($hosting->mayHost($withdrawn));
        self::assertTrue($hosting->mayHost(Uuid::v4()));
    }

    public function testAPermissionTurnedOnAgainAppliesToTheNextQuestion(): void
    {
        $settings = new PartySettings();
        $hosting = $settings->hosting();
        $user = Uuid::v4();
        $settings->setForUser($user, PartySettingDefinitions::MAY_HOST, false);
        self::assertFalse($hosting->mayHost($user));

        $settings->setForUser($user, PartySettingDefinitions::MAY_HOST, true);

        self::assertTrue($hosting->mayHost($user));
    }

    public function testAGuestIsRefusedHostingEvenWithThePermissionOn(): void
    {
        $settings = new PartySettings();
        $guest = Uuid::v4();
        $settings->setForUser($guest, PartySettingDefinitions::MAY_HOST, true);

        $settings->markGuest($guest);

        self::assertFalse($settings->hosting()->mayHost($guest));
        self::assertTrue($settings->hosting()->mayHost(Uuid::v4()));
    }
}
