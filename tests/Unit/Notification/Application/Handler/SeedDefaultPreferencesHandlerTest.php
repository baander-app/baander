<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Application\Handler;

use App\Notification\Application\DTO\SeedDefaultPreferencesCommand;
use App\Notification\Application\Handler\SeedDefaultPreferencesHandler;
use App\Notification\Domain\Model\NotificationPreference;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class SeedDefaultPreferencesHandlerTest extends TestCase
{
    public function testSeedsDefaultPreferencesForNewUser(): void
    {
        $preferenceRepository = $this->createMock(NotificationPreferenceRepositoryInterface::class);
        $userId = Uuid::generate();

        // 5 categories × 4 channels = 20 preferences
        $preferenceRepository->expects($this->exactly(20))->method('save');

        $handler = new SeedDefaultPreferencesHandler($preferenceRepository);
        $handler(new SeedDefaultPreferencesCommand($userId));
    }

    public function testSeedsCorrectDefaults(): void
    {
        $savedPreferences = [];
        $preferenceRepository = $this->createStub(NotificationPreferenceRepositoryInterface::class);
        $preferenceRepository->method('save')
            ->willReturnCallback(function (NotificationPreference $pref) use (&$savedPreferences): void {
                $savedPreferences[] = [
                    'category' => $pref->getCategory()->value,
                    'channel' => $pref->getChannel()->value,
                    'enabled' => $pref->isEnabled(),
                ];
            });

        $handler = new SeedDefaultPreferencesHandler($preferenceRepository);
        $handler(new SeedDefaultPreferencesCommand(Uuid::generate()));

        // Check that InApp is enabled for all categories
        $inAppPrefs = array_filter($savedPreferences, fn (array $p) => $p['channel'] === 'in_app');
        foreach ($inAppPrefs as $pref) {
            $this->assertTrue($pref['enabled']);
        }

        // Check that Security+Email is enabled
        $securityEmail = array_filter(
            $savedPreferences,
            fn (array $p) => $p['category'] === 'security' && $p['channel'] === 'email',
        );
        $this->assertCount(1, $securityEmail);
        $this->assertTrue(reset($securityEmail)['enabled']);

        // Check that Push is enabled for party invitations and new episodes alone, and Webhook for no category
        $pushPrefs = array_filter($savedPreferences, fn (array $p) => $p['channel'] === 'push');
        $this->assertCount(5, $pushPrefs);
        foreach ($pushPrefs as $pref) {
            $this->assertSame(in_array($pref['category'], ['party', 'podcasts'], true), $pref['enabled']);
        }

        $partyEmail = array_filter($savedPreferences, fn (array $p) => $p['category'] === 'party' && $p['channel'] === 'email');
        $this->assertCount(1, $partyEmail);
        $this->assertFalse(reset($partyEmail)['enabled']);

        $webhookPrefs = array_filter($savedPreferences, fn (array $p) => $p['channel'] === 'webhook');
        foreach ($webhookPrefs as $pref) {
            $this->assertFalse($pref['enabled']);
        }
    }
}
