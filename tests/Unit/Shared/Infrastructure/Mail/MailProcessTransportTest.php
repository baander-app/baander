<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Mail;

use App\Tests\Fixtures\Mail\SlowMailServer;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;

final class MailProcessTransportTest extends TestCase
{
    private const float SERVER_DELAY_SECONDS = 2.0;

    private SlowMailServer $server;

    protected function setUp(): void
    {
        $this->server = new SlowMailServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    public function testRequestsGoOnWhileAMailServerAnswersSlowly(): void
    {
        $answer = $this->send($this->server->start(self::SERVER_DELAY_SECONDS));

        self::assertSame([null], $answer['errors']);
        self::assertLessThan(self::SERVER_DELAY_SECONDS / 2, $answer['longestWithoutATick']);
        self::assertSame(1, $answer['releases'], 'The wait holds no database connection.');
        $mail = $this->server->received();
        self::assertStringStartsWith("MAIL FROM:<noreply@baander.app>\r\nRCPT TO:<ghita@baander.app>\r\n", $mail);
        self::assertStringContainsString('https://baander.app/reset#secret-token', $mail);
    }

    public function testAServerThatNeverAnswersEndsTheMailAfterAWhile(): void
    {
        self::assertSame(['The mail server did not take the message within 1 seconds.'], $this->send($this->server->start(20), maxSeconds: 1)['errors']);
    }

    public function testAMailThatWaitsTooLongForEarlierOnesIsGivenUp(): void
    {
        $errors = $this->send($this->server->start(self::SERVER_DELAY_SECONDS), longestTurn: 0.2, mails: 2)['errors'];

        self::assertSame(['The mail was not sent, because earlier ones took too long or the worker ends.', null], $errors);
    }

    public function testAFailureNamesNeitherTheRecipientNorThePassword(): void
    {
        $errors = $this->send('smtp://baander:mail-password@127.0.0.1:1')['errors'];

        self::assertSame(['The mail was not sent: Symfony\Component\Mailer\Exception\TransportException'], $errors);
    }

    public function testTheMailProcessInheritsNoOpenFileOfTheWorker(): void
    {
        $list = (string) tempnam(sys_get_temp_dir(), 'baander-open-files-');
        try {
            $command = 'sh ' . dirname(__DIR__, 4) . '/Fixtures/Mail/list-open-files.sh ' . $list . ' -t';

            self::assertSame([null], $this->send('sendmail://default?command=' . rawurlencode($command))['errors']);
            $inherited = (string) file_get_contents($list);
            self::assertStringContainsString($list, $inherited);
            self::assertStringNotContainsString('mail-beside-requests.php', $inherited);
        } finally {
            unlink($list);
        }
    }

    /** @return array{longestWithoutATick: float, releases: int, errors: list<string|null>} */
    private function send(string $dsn, int $maxSeconds = 30, float $longestTurn = 30, int $mails = 1): array
    {
        $probe = CoroutineProbe::create([dirname(__DIR__, 4) . '/Fixtures/Mail/mail-beside-requests.php', $dsn, (string) $maxSeconds, (string) $longestTurn, (string) $mails]);
        $probe->mustRun();

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
