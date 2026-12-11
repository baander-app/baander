<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Shared\Infrastructure\Swoole\ProcessPool\CpuProcessPool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CpuProcessPoolResultFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-cpu-pool-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testAResultIsWrittenUnderTheThirtyTwoHexDigestOfItsKeyAndReadBackByThatName(): void
    {
        $pool = new CpuProcessPool([], 1, new NullLogger(), resultDir: $this->directory);
        $key = CpuProcessPool::resultKey('segment', 'job-1', 3);

        new \ReflectionMethod($pool, 'writeResult')->invoke($pool, null, $key, 'ok', 'payload');

        $files = glob($this->directory . '/*.json') ?: [];
        self::assertCount(1, $files);
        self::assertMatchesRegularExpression('/\/[a-f0-9]{32}\.json\z/D', $files[0]);
        self::assertSame(['data' => 'payload', 'status' => 'ok'], $pool->readResult($key));
        self::assertNull($pool->readResult($key));
    }

    public function testTwoKeysGetTwoResultFiles(): void
    {
        $pool = new CpuProcessPool([], 1, new NullLogger(), resultDir: $this->directory);
        $write = new \ReflectionMethod($pool, 'writeResult');
        $write->invoke($pool, null, 'segment:job-1:0', 'ok', 'first');
        $write->invoke($pool, null, 'segment:job-1:1', 'ok', 'second');

        self::assertCount(2, glob($this->directory . '/*.json') ?: []);
        self::assertSame('second', $pool->readResult('segment:job-1:1')['data']);
        self::assertSame('first', $pool->readResult('segment:job-1:0')['data']);
    }
}
