<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Tests\Fixtures\Mail\SlowMailServer;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use PHPUnit\Framework\TestCase;

/** The requests run in a child process (reset-beside-request.php). */
final class PasswordResetTimingTest extends TestCase
{
    private const float SERVER_DELAY_SECONDS = 2.0;

    /** @use WebWorkerWithTwoConnections<OverlappingRequestsKernel> */
    use WebWorkerWithTwoConnections;

    private function kernel(string $directory, string $databaseUrl): OverlappingRequestsKernel
    {
        return new OverlappingRequestsKernel($directory, $databaseUrl);
    }

    public function testNothingAfterTheAnswerTellsWhetherAnAddressHasAnAccount(): void
    {
        $this->openLibrary(LibraryType::Music);
        $server = new SlowMailServer();
        try {
            $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Auth/reset-beside-request.php', $this->directory, $this->member->getEmail()]);
            $probe->setEnv([
                ...$probe->getEnv(),
                'BAANDER_DEPLOYMENT_PROFILE' => new DeploymentProfile(doctrinePoolSlots: 2)->toJson(),
                'MAILER_DSN' => $server->start(self::SERVER_DELAY_SECONDS),
            ]);
            $probe->setTimeout(120);
            $probe->run();
            self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
            ['unknown' => $unknown, 'member' => $member] = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            // The server takes one message only, so a mail to the unknown address would have kept this one out.
            self::assertStringStartsWith('MAIL FROM:', $server->received());
            self::assertStringContainsString('RCPT TO:<' . $this->member->getEmail() . '>', $server->received());
            self::assertStringContainsString('/reset-password#token=3D', $server->received());
            self::assertEqualsWithDelta($unknown['seconds'], $member['seconds'], self::SERVER_DELAY_SECONDS / 4, $probe->getOutput());
            self::assertSame(1, $member['processes']);
            self::assertSame($member['processes'], $unknown['processes'], 'Starting a process holds the worker, which everybody can see.');
        } finally {
            $server->stop();
        }
    }
}
