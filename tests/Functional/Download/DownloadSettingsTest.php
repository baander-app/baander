<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Tests\Functional\TestCase;

/**
 * A super admin sets each member's download permission and caps through the generic user
 * settings routes; the server's download capacity and retention are system settings.
 */
final class DownloadSettingsTest extends TestCase
{
    public function testANewMemberMayDownloadWithoutCapsAndCannotChangeThat(): void
    {
        $member = $this->createTestUser();

        $settings = $this->ownSettings($member);
        $ownChange = $this->authenticatedRequest('PUT', '/api/user/settings/download.max_active', $member, ['value' => 5]);

        self::assertTrue($settings['download.allowed']);
        self::assertSame('unlimited', $settings['download.max_quality']);
        self::assertSame(0, $settings['download.max_active']);
        self::assertSame(403, $ownChange->getStatusCode());
    }

    public function testOnlyASuperAdminChangesAMembersDownloadPermissionAndCaps(): void
    {
        $member = $this->createTestUser();
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/';
        $admin = $this->createAdminUser();
        $superAdmin = $this->createSuperAdminUser();
        $values = ['download.allowed' => false, 'download.max_quality' => '1080p', 'download.max_active' => 2];

        foreach ($values as $key => $value) {
            self::assertSame(403, $this->authenticatedRequest('PUT', $uri . $key, $admin, ['value' => $value])->getStatusCode(), $key);
            self::assertSame($value, $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri . $key, $superAdmin, ['value' => $value]), 200, 'data')['data']['value'], $key);
        }
        $offTheLadder = $this->authenticatedRequest('PUT', $uri . 'download.max_quality', $superAdmin, ['value' => 'source']);

        self::assertSame(422, $offTheLadder->getStatusCode());
        self::assertEquals($values, array_intersect_key($this->ownSettings($member), $values));
    }

    public function testTheServerAllowsOneDownloadEncodeAndKeepsFilesWithinItsDefaults(): void
    {
        $response = $this->authenticatedRequest('GET', '/api/admin/settings', $this->createSuperAdminUser());
        $settings = array_column($this->assertJsonResponse($response, 200, 'data')['data'], 'value', 'key');

        self::assertSame(1, $settings['download.slots']);
        self::assertSame(100, $settings['download.storage_limit_gb']);
        self::assertSame(24, $settings['download.grace_hours']);
        self::assertSame(30, $settings['download.unfetched_days']);
    }

    /** @return array<string, mixed> the values of the user's own settings, by key */
    private function ownSettings(User $user): array
    {
        $response = $this->authenticatedRequest('GET', '/api/user/settings', $user);

        return array_column($this->assertJsonResponse($response, 200, 'data')['data'], 'value', 'key');
    }
}
