<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Notification\Application\DTO\PushSubscriptionRegistration;
use App\Notification\Application\DTO\PushSubscriptionRegistrationResult;
use App\Notification\Infrastructure\Push\PushSubscriptionRepository;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use PHPUnit\Framework\TestCase;

/** The deletion of an account waits for a browser that registers for push, and takes the subscription along. */
final class AccountDeletionPushLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['push_subscriptions']);
        $this->observer->executeStatement('ALTER TABLE push_subscriptions ADD CONSTRAINT fk_push_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function testARegistrationAndTheDeletionOfTheAccountBothComplete(): void
    {
        $member = $this->user('Member');
        $subscriptions = new PushSubscriptionRepository($this->manager);
        $deletion = null;
        $wait = null;

        $this->writer->transactional(function () use ($subscriptions, $member, &$deletion, &$wait): void {
            self::assertSame(PushSubscriptionRegistrationResult::Created, $subscriptions->registerForUser($member['id'], $this->registration('first')));
            $deletion = $this->start('delete', $member['email']);
            $wait = $this->awaitWait($deletion);
            self::assertSame(PushSubscriptionRegistrationResult::Created, $subscriptions->registerForUser($member['id'], $this->registration('second')));
        });

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        // The registration runs in a savepoint, whose transaction the wait names instead of the account's row.
        self::assertStringContainsString('transactionid', (string) $wait);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM push_subscriptions'));
    }

    private function registration(string $browser): PushSubscriptionRegistration
    {
        return new PushSubscriptionRegistration("https://push.baander.app/{$browser}", 'key', 'auth', 'aes128gcm', serverKey: 'public');
    }
}
