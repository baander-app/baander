<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\OpenTelemetry;

use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;

final class TraceExportStallTest extends TestCase
{
    /** Exports one span to a collector that first answers 503 with a pause of a second, and times a ticker beside it. */
    private const string CHILD = <<<'PHP'
        require $argv[1];

        use App\Shared\Infrastructure\OpenTelemetry\InMemorySpanProcessor;
        use App\Shared\Infrastructure\OpenTelemetry\SpanBridge;
        use App\Shared\Infrastructure\OpenTelemetry\TracerProviderFactory;
        use App\Shared\Infrastructure\Swoole\HookFlags;
        use Swoole\Coroutine;

        Coroutine::set(['hook_flags' => HookFlags::webServer()]);
        Coroutine\run(static function (): void {
            $answers = ["HTTP/1.1 503 Service Unavailable\r\nRetry-After: 1\r\n", "HTTP/1.1 200 OK\r\n"];
            $requests = 0;
            $collector = new Coroutine\Server('127.0.0.1', 0);
            $collector->handle(static function (Coroutine\Server\Connection $connection) use ($answers, &$requests): void {
                $connection->recv();
                $connection->send(($answers[$requests++] ?? end($answers)) . "Content-Length: 0\r\nConnection: close\r\n\r\n");
                $connection->close();
            });
            Coroutine::create($collector->start(...));
            $export = static function () use ($collector): bool {
                $factory = new TracerProviderFactory(new InMemorySpanProcessor(new SpanBridge()), true, "http://127.0.0.1:{$collector->port}/v1/traces", 'test');
                $provider = $factory->create();
                $provider->getTracer('test')->spanBuilder('GET test')->startSpan()->end();

                return $provider->forceFlush();
            };
            $exporting = true;
            $longest = 0.0;
            Coroutine::create(static function () use (&$exporting, &$longest): void {
                $last = hrtime(true);
                while ($exporting) {
                    Coroutine::sleep(0.005);
                    $now = hrtime(true);
                    $longest = max($longest, ($now - $last) / 1e9);
                    $last = $now;
                }
            });
            $started = hrtime(true);
            $exported = $export();
            $seconds = (hrtime(true) - $started) / 1e9;
            $exporting = false;
            $collector->shutdown();
            echo json_encode(compact('exported', 'requests', 'seconds', 'longest'), JSON_THROW_ON_ERROR);
        });
        PHP;

    public function testAPauseTheCollectorAsksForHoldsUpNoOtherCoroutine(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The Swoole extension is required.');
        }
        $probe = CoroutineProbe::create(['-r', self::CHILD, dirname(__DIR__, 5) . '/vendor/autoload.php']);
        $probe->setTimeout(20);

        self::assertSame(0, $probe->run(), $probe->getErrorOutput());
        $result = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($result);
        self::assertTrue($result['exported']);
        self::assertSame(2, $result['requests']);
        self::assertGreaterThan(1.0, $result['seconds'], 'The exporter kept the pause.');
        self::assertLessThan(0.6, $result['longest'], 'Another coroutine waited for the exporter.');
    }
}
