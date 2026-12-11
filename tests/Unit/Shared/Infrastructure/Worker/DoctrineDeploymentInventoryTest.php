<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentOperatorManifest;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DoctrineDeploymentInventoryTest extends TestCase
{
    private const string NAMESPACE = 'inventory.baander.app';
    private const string BOOT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string DAEMON = 'inventory.baander.app:daemon';

    public function testTheDigestsAnOperatorManifestWritesReachTheDatabase(): void
    {
        $manifest = DeploymentOperatorManifest::fromJson(json_encode(DeploymentPairManifestTest::fields(), JSON_THROW_ON_ERROR), '/var/www/html');
        $environment = new DeploymentRuntimeEnvironment();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Reached the database.');
        $this->reserve($manifest->fingerprint($environment), $manifest->deploymentProfile->fingerprint(),
            $manifest->recipe(DeploymentUnit::Control, $environment)->fingerprint(), $manifest->recipe(DeploymentUnit::Execution, $environment)->fingerprint());
    }

    #[DataProvider('digestsOfAnotherLength')]
    public function testADigestOfAnotherLengthIsRefusedByItsFieldName(string $field, string $manifest, string $profile, string $control, string $execution): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($field);
        $this->reserve($manifest, $profile, $control, $execution);
    }

    /** @return iterable<string,array{string,string,string,string,string}> */
    public static function digestsOfAnotherLength(): iterable
    {
        yield 'a 64-digit manifest hash' => ['manifest hash', str_repeat('f', 64), str_repeat('d', 16), str_repeat('1', 64), str_repeat('2', 64)];
        yield 'a 64-digit profile fingerprint' => ['deployment profile fingerprint', str_repeat('f', 16), str_repeat('d', 64), str_repeat('1', 64), str_repeat('2', 64)];
        yield 'a 32-digit control recipe hash' => ['control recipe hash', str_repeat('f', 16), str_repeat('d', 16), str_repeat('1', 32), str_repeat('2', 64)];
        yield 'a 32-digit execution recipe hash' => ['execution recipe hash', str_repeat('f', 16), str_repeat('d', 16), str_repeat('1', 64), str_repeat('2', 32)];
    }

    private function reserve(string $manifest, string $profile, string $control, string $execution): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isAutoCommit')->willThrowException(new \RuntimeException('Reached the database.'));
        (new DoctrineDeploymentInventory($connection))->reserveBoot(self::NAMESPACE, self::BOOT, $manifest, $profile, self::DAEMON, $control, $execution);
    }
}
