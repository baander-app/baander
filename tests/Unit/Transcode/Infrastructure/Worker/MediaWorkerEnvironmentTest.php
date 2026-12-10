<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\Worker\MediaWorkerEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaWorkerEnvironmentTest extends TestCase
{
    public function testAcceptsCompleteInheritedIdentity(): void
    {
        $identity = MediaWorkerEnvironment::identity($this->environment());
        self::assertSame('media', $identity->workerId);
        self::assertSame(12, $identity->launchGeneration);
        self::assertSame(3, $identity->leaseEpoch);
    }

    public function testAProcessHostingTheMediaLoopAmongOtherRolesCarriesItsOwnWorkerId(): void
    {
        $environment = $this->environment();
        $environment['BAANDER_WORKER_ID'] = 'control-loops';
        $environment['BAANDER_WORKER_ROLES'] = 'relay,scheduler,media';

        $identity = MediaWorkerEnvironment::identity($environment);

        self::assertSame('control-loops', $identity->workerId);
        self::assertSame(12, $identity->launchGeneration);
    }

    /** @param array<string, string|null> $change */
    #[DataProvider('invalidIdentities')]
    public function testRejectsAProcessWithoutTheMediaRoleAndNoncanonicalIntegers(array $change): void
    {
        $environment = array_filter([...$this->environment(), ...$change], is_string(...));
        $this->expectException(\InvalidArgumentException::class);
        MediaWorkerEnvironment::identity($environment);
    }

    /** @return iterable<string, array{array<string, string|null>}> */
    public static function invalidIdentities(): iterable
    {
        yield 'no roles' => [['BAANDER_WORKER_ROLES' => null]];
        yield 'another role' => [['BAANDER_WORKER_ID' => 'consumer-0', 'BAANDER_WORKER_ROLES' => 'consumer']];
        yield 'roles without media' => [['BAANDER_WORKER_ID' => 'control-loops', 'BAANDER_WORKER_ROLES' => 'relay,scheduler']];
        yield 'malformed role list' => [['BAANDER_WORKER_ROLES' => 'media,media']];
        yield 'media worker ID without the role' => [['BAANDER_WORKER_ROLES' => 'scheduler']];
        yield 'no worker ID' => [['BAANDER_WORKER_ID' => null]];
        yield 'leading zero generation' => [['BAANDER_WORKER_GENERATION' => '01']];
        yield 'overflow epoch' => [['BAANDER_WORKER_LEASE_EPOCH' => '99999999999999999999999999']];
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        return [
            'BAANDER_WORKER_NAMESPACE' => 'test.baander.app',
            'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32),
            'BAANDER_WORKER_ID' => 'media',
            'BAANDER_WORKER_ROLES' => 'media',
            'BAANDER_WORKER_GENERATION' => '12',
            'BAANDER_WORKER_LEASE_EPOCH' => '3',
        ];
    }
}
