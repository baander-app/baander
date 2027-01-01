<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What the web server's boot takes from the service pools. Each worker is a fork of the booted master, so an
 * instance that is out at that point is missing from the pools of every worker for as long as it runs.
 */
final class ServerBootPoolsTest extends TestCase
{
    public function testTheBootLeavesEveryPoolWhole(): void
    {
        if ((getenv('OUTBOX_TEST_DATABASE_URL') ?: '') === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $directory = sys_get_temp_dir() . '/baander-server-boot-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            AccessTokenTestKey::create($directory);
            $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Swoole/server-boot-pools.php', $directory]);
            $probe->setTimeout(120);
            $probe->run();

            self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
            self::assertSame([], json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            new Filesystem()->remove($directory);
        }
    }
}
