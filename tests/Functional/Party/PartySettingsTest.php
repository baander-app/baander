<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Tests\Functional\TestCase;

/**
 * Each user decides whether party playback counts in their history, and only a super admin
 * decides whether a user may host; both are user settings with the generic settings routes.
 */
final class PartySettingsTest extends TestCase
{
    public function testANewUserMayHostAndHasPartyPlaybackCounted(): void
    {
        $settings = $this->ownSettings($this->createTestUser());

        self::assertTrue($settings['party.may_host']['value']);
        self::assertSame('default', $settings['party.may_host']['source']);
        self::assertTrue($settings['party.count_in_history']['value']);
        self::assertSame('default', $settings['party.count_in_history']['source']);
    }

    public function testAUserChangesWhetherPartyPlaybackCountsButNotWhetherTheyMayHost(): void
    {
        $user = $this->createTestUser();

        $counted = $this->authenticatedRequest('PUT', '/api/user/settings/party.count_in_history', $user, ['value' => false]);
        $hosting = $this->authenticatedRequest('PUT', '/api/user/settings/party.may_host', $user, ['value' => false]);
        $reset = $this->authenticatedRequest('DELETE', '/api/user/settings/party.may_host', $user);

        self::assertFalse($this->assertJsonResponse($counted, 200, 'data')['data']['value']);
        self::assertSame(403, $hosting->getStatusCode());
        self::assertSame(403, $reset->getStatusCode());
        $settings = $this->ownSettings($user);
        self::assertFalse($settings['party.count_in_history']['value']);
        self::assertTrue($settings['party.may_host']['value']);
    }

    public function testOnlyASuperAdminChangesWhoMayHost(): void
    {
        $user = $this->createTestUser();
        $permission = '/api/admin/users/' . $user->getPublicId()->toString() . '/settings/party.may_host';

        self::assertSame(403, $this->authenticatedRequest('PUT', $permission, $this->createAdminUser(), ['value' => false])->getStatusCode());
        self::assertTrue($this->ownSettings($user)['party.may_host']['value']);

        $changed = $this->authenticatedRequest('PUT', $permission, $this->createSuperAdminUser(), ['value' => false]);

        self::assertFalse($this->assertJsonResponse($changed, 200, 'data')['data']['value']);
        self::assertFalse($this->ownSettings($user)['party.may_host']['value']);
    }

    /** @return array<string, array<string, mixed>> the user's own settings, by key */
    private function ownSettings(User $user): array
    {
        $response = $this->authenticatedRequest('GET', '/api/user/settings', $user);

        return array_column($this->assertJsonResponse($response, 200, 'data')['data'], null, 'key');
    }
}
