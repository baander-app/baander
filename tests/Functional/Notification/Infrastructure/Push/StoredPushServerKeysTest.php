<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification\Infrastructure\Push;

use App\Notification\Application\DTO\PushServerKeys;
use App\Notification\Application\Port\WebhookSecretPortInterface;
use App\Notification\Infrastructure\Push\StoredPushServerKeys;
use App\Notification\Infrastructure\Webhook\WebhookSecretCodec;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;
use Minishlink\WebPush\VAPID;

final class StoredPushServerKeysTest extends TestCase
{
    public function testTheServerMakesOnePairAndKeepsItsPrivateKeySealed(): void
    {
        $made = $this->keys()->current();

        self::assertEquals($made, $this->keys()->current());
        self::assertSame(65, strlen(VAPID::validate(['subject' => 'mailto:push@baander.app', 'publicKey' => $made->publicKey, 'privateKey' => $made->privateKey])['publicKey']));
        $stored = $this->connection()->fetchAllAssociative('SELECT * FROM push_server_keys');
        self::assertCount(1, $stored);
        self::assertStringNotContainsString($made->privateKey, (string) json_encode($stored));
    }

    public function testThePairOfTheOperatorWinsAndNothingIsMade(): void
    {
        $keys = new StoredPushServerKeys($this->connection(), new WebhookSecretCodec('first secret'), 'operator-public', 'operator-private');

        self::assertEquals(new PushServerKeys('operator-public', 'operator-private'), $keys->current());
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM push_server_keys'));
    }

    public function testAPairSealedUnderAnEarlierSecretIsReplacedOnce(): void
    {
        $earlier = $this->keys()->current();
        $this->letItAge();

        $replaced = $this->keys('second secret')->current();

        self::assertNotSame($earlier->publicKey, $replaced->publicKey);
        self::assertEquals($replaced, $this->keys('second secret')->current());
    }

    public function testAProcessThatStillHasTheEarlierSecretDoesNotReplaceTheNewPair(): void
    {
        $this->keys()->current();
        $this->letItAge();
        $replaced = $this->keys('second secret')->current();

        try {
            $this->keys()->current();
            self::fail('The earlier secret opens nothing.');
        } catch (\RuntimeException $refusal) {
            self::assertStringNotContainsString($replaced->publicKey, $refusal->getMessage());
        }

        self::assertEquals($replaced, $this->keys('second secret')->current());
    }

    /** The other process comes in between the reading and the writing of this one. */
    public function testOfTwoProcessesThatMakeOrReplaceThePairAtOnceOneWins(): void
    {
        foreach (['first secret', 'second secret'] as $secret) {
            $this->letItAge();
            $theirs = null;
            $mine = new StoredPushServerKeys($this->connection(), $this->sealingAfter($secret, function () use ($secret, &$theirs): void {
                $theirs = $this->keys($secret)->current();
            }), '', '')->current();

            self::assertEquals($theirs, $mine, "With the {$secret}");
        }
    }

    public function testARunningProcessFollowsAReplacement(): void
    {
        $running = $this->keys('second secret');
        $before = $running->current();
        $this->connection()->executeStatement('DELETE FROM push_server_keys');
        $after = $this->keys('second secret')->current();

        self::assertNotEquals($before, $after);
        self::assertEquals($after, $running->current());
    }

    private function letItAge(): void
    {
        $this->connection()->executeStatement("UPDATE push_server_keys SET created_at = now() - INTERVAL '2 hours'");
    }

    private function keys(string $secret = 'first secret'): StoredPushServerKeys
    {
        return new StoredPushServerKeys($this->connection(), new WebhookSecretCodec($secret), '', '');
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function sealingAfter(string $secret, \Closure $meanwhile): WebhookSecretPortInterface
    {
        return new readonly class(new WebhookSecretCodec($secret), $meanwhile) implements WebhookSecretPortInterface {
            public function __construct(private WebhookSecretPortInterface $codec, private \Closure $meanwhile) {}

            public function encrypt(string $secret): string
            {
                ($this->meanwhile)();

                return $this->codec->encrypt($secret);
            }

            public function decrypt(string $encryptedSecret): string
            {
                return $this->codec->decrypt($encryptedSecret);
            }
        };
    }
}
