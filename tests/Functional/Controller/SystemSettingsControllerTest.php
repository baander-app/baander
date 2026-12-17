<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Shared\Application\Http\BaanderHeader;
use App\Tests\Functional\TestCase;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

final class SystemSettingsControllerTest extends TestCase
{
    public function testDefinitionDiscoveryOmitsFeatureManagedPreferences(): void
    {
        $response = $this->authenticatedRequest('GET', '/api/admin/settings/definitions', $this->createSuperAdminUser());
        $definitions = array_column($this->assertJsonResponse($response, 200, 'data')['data'], null, 'key');
        foreach ((new AccountPreferenceDefinitions())->definitions() as $definition) {
            $this->assertArrayNotHasKey($definition->key, $definitions);
        }
        $this->assertArrayHasKey('i18n.default_language', $definitions);
    }

    public function testGetReturnsEveryDefinedSettingWithItsDefault(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('GET', '/api/admin/settings', $superAdmin);
        $settings = $this->byKey($this->assertJsonResponse($response, 200, 'data')['data']);

        $this->assertSame(320, $settings['transcode.max_bitrate']['value']);
        $this->assertFalse($settings['transcode.max_bitrate']['isExplicit']);
        $this->assertTrue($settings['admin.can_view_users']['value']);
        $this->assertSame('en', $settings['i18n.default_language']['value']);
        $this->assertFalse($settings['diagnostics.spans_enabled']['value']);
        $this->assertFalse($settings['diagnostics.spans_enabled']['isExplicit']);
    }

    public function testDefinitionsDescribeEverySettingForTheAdminPage(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('GET', '/api/admin/settings/definitions', $admin);
        $definitions = $this->byKey($this->assertJsonResponse($response, 200, 'data')['data']);

        $diagnostics = $definitions['diagnostics.spans_enabled'];
        $this->assertSame('boolean', $diagnostics['type']);
        $this->assertSame('system', $diagnostics['scope']);
        $this->assertFalse($diagnostics['default']);
        $this->assertTrue($diagnostics['enforced']);

        $bitrate = $definitions['transcode.max_bitrate'];
        $this->assertSame('enum', $bitrate['type']);
        $this->assertSame('system', $bitrate['scope']);
        $this->assertSame(['value' => 192, 'label' => '192 kbps'], $bitrate['options'][1]);
        $this->assertTrue($bitrate['enforced']);

        $implementation = $definitions['transcode.aac_implementation'];
        $this->assertSame('enum', $implementation['type']);
        $this->assertSame('bac', $implementation['default']);
        $this->assertSame(['bac', 'fdk_aac', 'ffmpeg'], array_column($implementation['options'], 'value'));
        $this->assertSame(['value' => 'bac', 'label' => 'Bånder Audio Core'], $implementation['options'][0]);
        $this->assertSame(['value' => 'fdk_aac', 'label' => 'Fraunhofer fdk-aac'], $implementation['options'][1]);
        $this->assertTrue($implementation['enforced']);
    }

    public function testThePartySettingsAreDescribedForTheAdminPageUnderTheirGroup(): void
    {
        $response = $this->authenticatedRequest('GET', '/api/admin/settings/definitions', $this->createSuperAdminUser());
        $definitions = $this->byKey($this->assertJsonResponse($response, 200, 'data')['data']);

        $fields = array_flip(['type', 'scope', 'label', 'group', 'default', 'min', 'max', 'editRole']);
        $partyKeys = array_flip([
            'party.enabled',
            'party.max_members',
            'party.max_concurrent',
            'party.max_transcode_slots',
            'party.count_in_history',
            'party.may_host',
        ]);
        $party = array_intersect_key($definitions, $partyKeys);
        $described = array_map(static fn (array $definition): array => array_intersect_key($definition, $fields), $party);

        $this->assertSame([
            'party.enabled' => ['type' => 'boolean', 'scope' => 'system', 'label' => 'Parties', 'group' => 'Parties', 'default' => true, 'min' => null, 'max' => null, 'editRole' => 'ROLE_SUPER_ADMIN'],
            'party.max_members' => ['type' => 'integer', 'scope' => 'system', 'label' => 'Largest party', 'group' => 'Parties', 'default' => 50, 'min' => 2, 'max' => 50, 'editRole' => 'ROLE_SUPER_ADMIN'],
            'party.max_concurrent' => ['type' => 'integer', 'scope' => 'system', 'label' => 'Parties at once', 'group' => 'Parties', 'default' => 10, 'min' => 1, 'max' => null, 'editRole' => 'ROLE_SUPER_ADMIN'],
            'party.max_transcode_slots' => ['type' => 'integer', 'scope' => 'system', 'label' => 'Transcode slots per party', 'group' => 'Parties', 'default' => 4, 'min' => 1, 'max' => null, 'editRole' => 'ROLE_SUPER_ADMIN'],
            'party.count_in_history' => ['type' => 'boolean', 'scope' => 'user', 'label' => 'Count party playback in history', 'group' => 'Parties', 'default' => true, 'min' => null, 'max' => null, 'editRole' => 'ROLE_USER'],
            'party.may_host' => ['type' => 'boolean', 'scope' => 'user', 'label' => 'May host parties', 'group' => 'Parties', 'default' => true, 'min' => null, 'max' => null, 'editRole' => 'ROLE_SUPER_ADMIN'],
        ], $described);
    }

    public function testTheBackendHonoursEverySettingItDefines(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('GET', '/api/admin/settings/definitions', $admin);
        $definitions = $this->assertJsonResponse($response, 200, 'data')['data'];

        $unenforcedKeys = array_column(
            array_filter($definitions, static fn (array $definition): bool => $definition['enforced'] !== true),
            'key',
        );
        sort($unenforcedKeys);
        // The admin page marks these "Not yet enforced": nothing reads the download caps, capacity or retention yet.
        $this->assertSame([
            'download.grace_hours',
            'download.max_active',
            'download.max_quality',
            'download.slots',
            'download.storage_limit_gb',
            'download.unfetched_days',
        ], $unenforcedKeys);
    }

    public function testPatchStoresTypedValuesAndReturnsTheSettings(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
            'settings' => ['transcode.max_bitrate' => 192, 'metadata.auto_sync' => true],
        ]);
        $settings = $this->byKey($this->assertJsonResponse($response, 200, 'data')['data']);

        $this->assertSame(192, $settings['transcode.max_bitrate']['value']);
        $this->assertTrue($settings['transcode.max_bitrate']['isExplicit']);
        $this->assertTrue($settings['metadata.auto_sync']['value']);
    }

    public function testPatchWithOneInvalidValueRejectsTheWholeRequest(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
            'settings' => ['i18n.default_language' => 'da', 'transcode.max_bitrate' => 999],
        ]);
        $body = $this->assertJsonResponse($response, 422, 'error');

        $this->assertSame(['transcode.max_bitrate'], array_keys($body['error']['details']));
        $this->assertSame('en', $this->setting($superAdmin, 'i18n.default_language')['value']);
        $this->assertFalse($this->setting($superAdmin, 'i18n.default_language')['isExplicit']);
    }

    public function testPatchRejectsTheAacImplementationValueFromBeforeTheRename(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
            'settings' => ['transcode.aac_implementation' => 'baac'],
        ]);
        $body = $this->assertJsonResponse($response, 422, 'error');

        $this->assertSame(['transcode.aac_implementation'], array_keys($body['error']['details']));
        $this->assertSame('bac', $this->setting($superAdmin, 'transcode.aac_implementation')['value']);
        $this->assertFalse($this->setting($superAdmin, 'transcode.aac_implementation')['isExplicit']);
    }

    public function testPatchWithUnknownKeyIsRejectedNamingTheKey(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
            'settings' => ['some.key' => 'value'],
        ]);
        $body = $this->assertJsonResponse($response, 422, 'error');

        $this->assertArrayHasKey('some.key', $body['error']['details']);
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $this->client->request('PATCH', '/api/admin/settings', [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $superAdmin->getId()->toString(),
        ], '{"settings": {');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testRolesGateReadsAndWrites(): void
    {
        $user = $this->createTestUser();
        $admin = $this->createAdminUser();
        $superAdmin = $this->createSuperAdminUser();
        $patch = ['settings' => ['metadata.auto_sync' => true]];

        $this->assertSame(403, $this->authenticatedRequest('GET', '/api/admin/settings', $user)->getStatusCode());
        $this->assertSame(403, $this->authenticatedRequest('PATCH', '/api/admin/settings', $user, $patch)->getStatusCode());
        $this->assertSame(200, $this->authenticatedRequest('GET', '/api/admin/settings', $admin)->getStatusCode());
        $this->assertSame(403, $this->authenticatedRequest('PATCH', '/api/admin/settings', $admin, $patch)->getStatusCode());
        $this->assertSame(403, $this->authenticatedRequest('DELETE', '/api/admin/settings/metadata.auto_sync', $admin)->getStatusCode());
        $this->assertSame(200, $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, $patch)->getStatusCode());
        $this->assertSame(200, $this->authenticatedRequest('DELETE', '/api/admin/settings/metadata.auto_sync', $superAdmin)->getStatusCode());
    }

    public function testDeleteResetsASettingToItsDefault(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
            'settings' => ['transcode.max_bitrate' => 128],
        ]);

        $response = $this->authenticatedRequest('DELETE', '/api/admin/settings/transcode.max_bitrate', $superAdmin);
        $setting = $this->assertJsonResponse($response, 200, 'data')['data'];

        $this->assertSame(320, $setting['value']);
        $this->assertFalse($setting['isExplicit']);
        $this->assertSame(320, $this->setting($superAdmin, 'transcode.max_bitrate')['value']);
    }

    public function testSpanCaptureCanBeEnabledDisabledAndReset(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        foreach ([true, false] as $enabled) {
            $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $superAdmin, [
                'settings' => ['diagnostics.spans_enabled' => $enabled],
            ]);
            $settings = $this->byKey($this->assertJsonResponse($response, 200, 'data')['data']);
            $this->assertSame($enabled, $settings['diagnostics.spans_enabled']['value']);
            $this->assertTrue($settings['diagnostics.spans_enabled']['isExplicit']);
        }

        $response = $this->authenticatedRequest('DELETE', '/api/admin/settings/diagnostics.spans_enabled', $superAdmin);
        $setting = $this->assertJsonResponse($response, 200, 'data')['data'];
        $this->assertFalse($setting['value']);
        $this->assertFalse($setting['isExplicit']);
        $this->assertFalse($this->setting($superAdmin, 'diagnostics.spans_enabled')['value']);
    }

    public function testDeletingAnUnsetSettingSucceeds(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('DELETE', '/api/admin/settings/lyrics.auto_fetch', $superAdmin);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDeletingAnUnknownSettingIsNotFound(): void
    {
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('DELETE', '/api/admin/settings/unknown.key', $superAdmin);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testStoredValueThatIsNoLongerAllowedIsShownInvalidAndTheDefaultApplies(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        static::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO system_settings (key, value) VALUES ('transcode.max_bitrate', '999')",
        );

        $setting = $this->setting($superAdmin, 'transcode.max_bitrate');

        $this->assertSame(320, $setting['value']);
        $this->assertSame(999, $setting['storedValue']);
        $this->assertFalse($setting['storedValueValid']);
    }

    /**
     * @return array<string, mixed>
     */
    private function setting(User $user, string $key): array
    {
        $response = $this->authenticatedRequest('GET', '/api/admin/settings', $user);

        return $this->byKey($this->assertJsonResponse($response, 200, 'data')['data'])[$key];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, array<string, mixed>>
     */
    private function byKey(array $items): array
    {
        return array_column($items, null, 'key');
    }
}
