<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeaseAgentProcessTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-lease-helper-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->directory . '/bin', 0700, true);
        // Replies as the real helper does, once the test lets it.
        file_put_contents($this->directory . '/bin/worker-lease-agent.php', <<<'PHP'
<?php
while (!is_file(__DIR__ . '/reply')) { usleep(500); }
$request = json_decode(base64_decode($argv[1]), true);
echo json_encode(['action' => $request['action'], 'sequence' => $request['sequence'], 'success' => true, 'category' => 'acquired', 'lease' => ['namespace' => $request['namespace'], 'bootId' => $request['bootId'], 'epoch' => 1]]);
PHP);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/bin');
        rmdir($this->directory);
    }

    /** @return iterable<string, array{int, array{running: bool, category: string, lease: bool}}> */
    public static function exits(): iterable
    {
        yield 'before the status read that finds the deadline passed' => [1, ['running' => false, 'category' => 'acquired', 'lease' => true]];
        yield 'between that read and the stop request' => [2, ['running' => false, 'category' => 'timeout', 'lease' => false]];
    }

    /**
     * The first poll comes at the deadline and reads the helper's status twice at most: a helper
     * found running is asked to stop, and the stop request reads the status again.
     *
     * @param array{running: bool, category: string, lease: bool} $expected
     */
    #[DataProvider('exits')]
    public function testAHelperThatExitsDuringThePollAtTheDeadlineSettlesInThatPoll(int $read, array $expected): void
    {
        $code = <<<'PHP'
namespace App\Shared\Infrastructure\Worker;
function proc_get_status($process): array
{
    static $reads = 0;
    [, , $directory, $exitsBefore] = $_SERVER['argv'];
    // The first read of all is the start's.
    if (++$reads === (int) $exitsBefore + 1) {
        $pid = \proc_get_status($process)['pid'];
        touch($directory . '/bin/reply');
        for ($deadline = microtime(true) + 5; preg_match('/\) Z /', (string) file_get_contents("/proc/$pid/stat")) !== 1;) {
            if (microtime(true) > $deadline) { throw new \RuntimeException('The helper did not exit.'); }
            usleep(500);
        }
    }
    return \proc_get_status($process);
}
require $argv[1] . '/vendor/autoload.php';
$request = ['action' => 'acquire', 'sequence' => 1, 'namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32), 'epoch' => null, 'ttlSeconds' => 60, 'timeoutSeconds' => 15];
$agent = LeaseAgentProcess::start($request, $argv[2], 100.0, 2.0);
$running = $agent->poll(102.0);
$result = $agent->takeResult();
echo json_encode(['running' => $running, 'category' => $result['category'] ?? null, 'lease' => isset($result['lease'])]);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 5), $this->directory, (string) $read], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $output . $errors);
        self::assertSame($expected, json_decode($output, true), $output . $errors);
    }
}
