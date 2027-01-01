<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Notification\Application\Port\PushDeliveryPortInterface;
use App\Notification\Application\Port\PushServerKeysInterface;
use Minishlink\WebPush\VAPID;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** VAPID keys are optional configuration: without them the server makes its own pair, so that push works on every installation. */
final class PushWithoutVapidKeysTest extends KernelTestCase
{
    private const array KEYS = ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'];

    /** @var array<string, array{mixed, mixed, string|false}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $name) {
            $this->saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            $_ENV[$name] = '';
            $_SERVER[$name] = '';
            putenv($name . '=');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->saved as $name => [$env, $server, $process]) {
            unset($_ENV[$name], $_SERVER[$name]);
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            putenv($process === false ? $name : $name . '=' . $process);
        }
    }

    public function testTheServerUsesAPairOfItsOwn(): void
    {
        self::bootKernel();
        self::assertInstanceOf(PushDeliveryPortInterface::class, self::getContainer()->get(PushDeliveryPortInterface::class));
        $keys = self::getContainer()->get(PushServerKeysInterface::class);

        $pair = $keys->current();

        self::assertSame(65, strlen(VAPID::validate(['subject' => 'mailto:push@baander.app', 'publicKey' => $pair->publicKey, 'privateKey' => $pair->privateKey])['publicKey']));
        self::assertEquals($pair, $keys->current());
    }
}
