<?php

declare(strict_types=1);

/*
 * Child process of MailProcessTransportTest: coroutines send mails at once as a web worker does, while another one
 * ticks, and this file is open.
 *
 * Arguments: the DSN, the most seconds for a mail, the most seconds that one waits for its turn, and how many there
 * are. Prints as JSON the longest time without a tick, how often a connection was given back, and the error of each
 * mail in the order in which they ended.
 */

use App\Shared\Infrastructure\Doctrine\PooledDatabase;
use App\Shared\Infrastructure\Mail\MailProcessTransport;
use App\Shared\Infrastructure\Swoole\HookFlags;
use App\Tests\Fixtures\Transcode\PooledConnection;
use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManager;
use Swoole\Coroutine;
use Swoole\Runtime;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $dsn, $maxSeconds, $longestTurn, $mails] = $_SERVER['argv'];
$open = fopen(__FILE__, 'r');
Runtime::enableCoroutine(HookFlags::webServer());
Coroutine\run(static function () use ($dsn, $maxSeconds, $longestTurn, $mails): void {
    $connection = new PooledConnection();
    $manager = new ReflectionClass(EntityManager::class)->newInstanceWithoutConstructor();
    $database = new PooledDatabase($manager, $connection, new EventManager(), new Swoole());
    $transport = new MailProcessTransport(Transport::fromDsn($dsn), $database, $dsn, maxSeconds: (float) $maxSeconds, longestTurnSeconds: (float) $longestTurn);
    $errors = [];
    $longest = 0.0;
    $last = microtime(true);
    for ($i = 0; $i < (int) $mails; ++$i) {
        Coroutine::create(static function () use ($transport, &$errors): void {
            try {
                $transport->send(new Email()->from('noreply@baander.app')->to('ghita@baander.app')->subject('Ny adgangskode')->text('https://baander.app/reset#secret-token'));
                $errors[] = null;
            } catch (Throwable $failure) {
                $errors[] = $failure->getMessage();
            }
        });
    }
    // The coroutines that send have run until their first wait by now, which is part of the time without a tick.
    do {
        Coroutine::sleep(0.01);
        $longest = max($longest, microtime(true) - $last);
        $last = microtime(true);
    } while (count($errors) < (int) $mails);
    echo json_encode(['longestWithoutATick' => $longest, 'releases' => $connection->releases, 'errors' => $errors], JSON_THROW_ON_ERROR);
});
