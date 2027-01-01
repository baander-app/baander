<?php

declare(strict_types=1);

/*
 * Child process of SharedRequestStateTest: reads what the requests of a web worker share, at rest and before each
 * of a request's first statements, and compares the two. A statement is where a request may wait and let another
 * one run, so a value that differs there is seen or overwritten by that other request. Another member sends each
 * request just before, and at rest no shared object may hold a text of either of them.
 *
 * Arguments: the directory of the kernel with the two members (members.json) and the requests (requests.json), and
 * `shared` when the kernel shares members on purpose. Prints as JSON the number of shared objects, the status of
 * each request, and the requests by property that differed or that left a member behind.
 */

use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Swoole\SharedObjects;
use App\Tests\Fixtures\Swoole\StatementObserver;
use App\Tests\Fixtures\Transcode\CoroutineRequests;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

const OBSERVED_STATEMENTS = 6;

[, $directory, $variant] = array_map(strval(...), $_SERVER['argv']);
$kernel = new OverlappingRequestsKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'), $variant === 'shared');
$kernel->boot();
$container = $kernel->getContainer();
$pools = $container->get('oauth.acceptance.service_pools');
if (!$container instanceof Container || !$pools instanceof ServicePoolContainer) {
    throw new LogicException('The kernel does not expose its service pools.');
}
$members = json_decode((string) file_get_contents($directory . '/members.json'), true, flags: JSON_THROW_ON_ERROR);
$traces = array_merge(...array_column($members, 'traces'));
[$observedMember, $otherMember] = array_map(static fn (array $member): CoroutineRequests => new CoroutineRequests($container, $member['key'], $member['token']), $members);

Coroutine\run(static function () use ($container, $pools, $observedMember, $otherMember, $traces, $directory): void {
    $sender = 0;
    /** Runs the request in $count coroutines at once and waits for their ends, which give the pooled services back. */
    $send = static function (CoroutineRequests $requests, string $method, string $path, ?array $body = null, int $count = 1) use (&$sender): void {
        $group = new WaitGroup($count);
        for ($i = 0; $i < $count; ++$i) {
            $requests->run(static function () use ($requests, $method, $path, $body, $group, &$sender): void {
                $sender = Coroutine::getCid();
                Coroutine::defer(static fn () => $group->done());
                $requests->send($method, $path, $body);
            });
        }
        $group->wait();
    };
    // Two instances of each pool, so that what they have in common is found.
    $send($observedMember, 'GET', '/api/auth/me', count: 3);

    $objects = 0;
    $changed = [];
    $leftBehind = [];
    foreach (json_decode((string) file_get_contents($directory . '/requests.json'), true, flags: JSON_THROW_ON_ERROR) as [$method, $path, $body]) {
        // The first time fills caches; the other member's request then overwrites what is not one.
        $send($observedMember, $method, $path, $body);
        $send($otherMember, $method, $path, $body);
        $atRest = SharedObjects::read($container, $pools, $traces);
        $objects = max($objects, $atRest->objects);
        foreach ($atRest->known as $property) {
            $leftBehind[$property][$method . ' ' . $path] = true;
        }
        $observed = 0;
        StatementObserver::$before = static function () use ($container, $pools, $atRest, $method, $path, &$observed, &$sender, &$changed): void {
            if (Coroutine::getCid() !== $sender || ++$observed > OBSERVED_STATEMENTS) {
                return;
            }
            foreach ($atRest->differences(SharedObjects::read($container, $pools)) as $property) {
                $changed[$property][$method . ' ' . $path] = true;
            }
        };
        try {
            $send($observedMember, $method, $path, $body);
        } finally {
            StatementObserver::$before = null;
        }
    }
    echo json_encode([
        'objects' => $objects,
        'statuses' => array_map(static fn (array $answer): int => $answer['status'], $observedMember->answers),
        'changed' => array_map(array_keys(...), $changed),
        'leftBehind' => array_map(array_keys(...), $leftBehind),
    ], JSON_THROW_ON_ERROR);
});
