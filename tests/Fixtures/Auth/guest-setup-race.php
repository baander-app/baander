<?php

declare(strict_types=1);

/*
 * Child process of GuestSetupRedemptionTest: completes a guest's setup with a setup token, as
 * the setup page does, over its own PostgreSQL session, so it can wait on the account's row
 * lock while the test process holds a competing redemption or a new link open.
 *
 * Arguments: the shared directory (JWT keys and logs of the kernel), the application name to
 * report in pg_stat_activity, the client IP, the setup path and the JSON body. The request
 * gets its DPoP nonce from a nonce-less proof first, as a browser does. Prints the status and
 * the decoded body of the answer as JSON.
 */

use App\Tests\Fixtures\Auth\PasswordChangeOAuthKernel;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// The test process gets its environment from tests/bootstrap.php; a child process
// has only the real environment, so load the same .env files here.
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
(new Dotenv())->bootEnv(dirname(__DIR__, 3) . '/.env');

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 6) {
    throw new InvalidArgumentException('Expected five arguments.');
}
[, $directory, $application, $ip, $path, $json] = array_map(strval(...), $arguments);
$url = getenv('OUTBOX_TEST_DATABASE_URL');
if (!is_string($url) || $url === '') {
    throw new LogicException('OUTBOX_TEST_DATABASE_URL must name a disposable PostgreSQL database.');
}

// The test's own kernel, so a passkey registration the test started verifies against the same relying party.
$kernel = new PasswordChangeOAuthKernel($directory, $url);
$kernel->boot();
$manager = $kernel->getContainer()->get('oauth.acceptance.entity_manager');
if (!$manager instanceof EntityManagerInterface) {
    throw new LogicException('The acceptance entity manager is not exposed.');
}
$connection = $manager->getConnection();
$connection->executeQuery("SELECT set_config('application_name', :name, false)", ['name' => $application])->free();

$origin = 'https://baander.app';
$key = new SignedDpopProof();
$send = static function (string $proof) use ($kernel, $ip, $origin, $path, $json): Response {
    $request = Request::create($origin . $path, 'POST', server: [
        'REMOTE_ADDR' => $ip,
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ], content: $json);
    $request->headers->set('DPoP', $proof);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
};

$challenge = $send($key->create('POST', $origin . $path, 'no-access-token'));
$nonce = $challenge->headers->get('DPoP-Nonce');
if ($challenge->getStatusCode() !== 400 || !is_string($nonce)) {
    throw new RuntimeException('No nonce challenge: ' . $challenge->getContent());
}
$response = $send($key->createWithNonce('POST', $origin . $path, $nonce));

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
], JSON_THROW_ON_ERROR);
