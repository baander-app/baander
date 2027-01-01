<?php

declare(strict_types=1);

/*
 * Child process of ServerBootPoolsTest: runs app:serve up to the point where it would start the server and
 * fork its workers. Argument: the directory of the kernel. Prints as JSON how many instances each pool still
 * counts as assigned, by service, without the pools that have none.
 */

use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerRunCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\DiServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// The test process gets its environment from tests/bootstrap.php; a child process
// has only the real environment, so load the same .env files here.
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

[, $directory] = array_map(strval(...), $_SERVER['argv']);
$kernel = new ProductionOAuthKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$command = new Application($kernel)->find('app:serve');
$pools = $kernel->getContainer()->get('oauth.acceptance.service_pools');
if (!$command instanceof ServerRunCommand || !$pools instanceof ServicePoolContainer) {
    throw new LogicException('The kernel does not expose the server command and the service pools.');
}
$command->enableTestMode();
// Through the command alone: the console's own events would take a dispatcher again.
$command->run(new ArrayInput(['--port' => '19501', '--api-port' => '19200']), new NullOutput());

$assigned = [];
foreach ($pools->getPools() as $pool) {
    if ($pool instanceof BaseServicePool && $pool->getAssignedCount() > 0) {
        $name = $pool instanceof DiServicePool ? new ReflectionProperty($pool, 'wrappedServiceId')->getValue($pool) : $pool::class;
        $assigned[$name] = $pool->getAssignedCount();
    }
}
echo json_encode($assigned, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
