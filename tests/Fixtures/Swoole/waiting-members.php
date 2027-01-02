<?php

declare(strict_types=1);

/*
 * Child process of OverlappingMembersTest: in one process with three database connections, three members search at
 * other servers, which answer slowly, and a fourth reads the database meanwhile.
 *
 * Argument: the directory of the kernel with the members (members.json). Prints as JSON the paths in the order in
 * which they were answered, each with its status.
 */

use App\Shared\Infrastructure\Swoole\HookFlags;
use App\Tests\Fixtures\Swoole\SlowProviders;
use App\Tests\Fixtures\Swoole\SlowProvidersKernel;
use App\Tests\Fixtures\Transcode\CoroutineRequests;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

const READ = '/api/auth/me';
const SEARCHES = ['/api/metadata/search/artist?q=Savage%20Rose', '/api/metadata/search/album?q=Dødens%20triumf', '/api/lyrics/search?q=Dear%20Little%20Mother'];

$directory = (string) $_SERVER['argv'][1];
$kernel = new SlowProvidersKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$container = $kernel->getContainer();
$members = json_decode((string) file_get_contents($directory . '/members.json'), true, flags: JSON_THROW_ON_ERROR);

Coroutine\run(static function () use ($container, $members): void {
    Runtime::setHookFlags(HookFlags::webServer());
    $requests = array_map(static fn (array $member): CoroutineRequests => new CoroutineRequests($container, $member['key'], $member['token']), $members);
    $reader = array_pop($requests);
    $reader->warmUp(READ);
    $answers = [];
    $group = new WaitGroup();
    $ask = static function (CoroutineRequests $member, string $path) use ($group, &$answers): void {
        $group->add();
        $member->run(static function () use ($member, $path, $group, &$answers): void {
            Coroutine::defer(static fn () => $group->done());
            $answers[] = [$path, $member->send('GET', $path)['status']];
        });
    };
    array_map($ask, $requests, SEARCHES);
    Coroutine::sleep(SlowProviders::SECONDS / 4);
    $ask($reader, READ);
    $group->wait();
    echo json_encode($answers, JSON_THROW_ON_ERROR);
});
