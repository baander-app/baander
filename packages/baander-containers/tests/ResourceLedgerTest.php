<?php

declare(strict_types=1);

namespace Baander\Containers\Tests;

use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Filesystem\FileLock;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Containers\Resources\ResourceKind;
use PHPUnit\Framework\TestCase;

final class ResourceLedgerTest extends TestCase
{
    private string $directory;
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-resource-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }
    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }
    private function ledger(): ResourceLedger
    {
        $environment = array_replace(getenv(), ['RESOURCE_TEST_STATE' => $this->directory]);
        $client = new Client(new EngineExecutor(ExecutionContext::bounded(10, $environment)), new Target(dirname(__DIR__, 3) . '/packages/baander-containers/tests/Fixtures/resource-ledger-docker.php', 'unix:///baander.app/docker.sock', 'owned-daemon', null, null), $environment);
        return new ResourceLedger($this->directory . '/receipt.json', $client, $environment);
    }
    public function testFailedRemovalRetainsReceiptAndRetryProvesAbsence(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        touch($this->directory . '/fail-remove');
        $report = $ledger->cleanup(10);
        self::assertFalse($report->successful());
        self::assertFileExists($this->directory . '/receipt.json');
        self::assertFileExists($this->directory . '/resource.json');
        unlink($this->directory . '/fail-remove');
        self::assertTrue($ledger->cleanup(10)->successful());
        self::assertFileDoesNotExist($this->directory . '/resource.json');
        self::assertFileDoesNotExist($this->directory . '/receipt.json');
    }
    public function testUncertainCreationIsReconciledByLabelAndForeignResourceIsRetained(): void
    {
        $ledger = $this->ledger();
        touch($this->directory . '/fail-create');
        try {
            $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
            self::fail('Expected failed create');
        } catch (\RuntimeException) {
        }
        self::assertFileExists($this->directory . '/receipt.json');
        $resource = json_decode(file_get_contents($this->directory . '/resource.json'), true);
        $resource['Config']['Labels'] = ['foreign' => 'resource'];
        file_put_contents($this->directory . '/resource.json', json_encode($resource));
        self::assertFalse($ledger->cleanup(10)->successful());
        self::assertFileExists($this->directory . '/resource.json');
        self::assertFileExists($this->directory . '/receipt.json');
    }
    public function testInterruptedRunsAreCleanedUpFromTheReceiptsOfOneDirectory(): void
    {
        $environment = array_replace(getenv(), ['RESOURCE_TEST_STATE' => $this->directory]);
        $this->ledger()->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $receipt = $this->directory . '/receipt.json';
        mkdir($this->directory . '/nested');
        copy($receipt, $this->directory . '/nested/receipt.json');
        file_put_contents($this->directory . '/state.json', '{"version":1,"phase":"running"}');
        self::assertSame([$receipt], ResourceLedger::receipts($this->directory));
        self::assertSame([], ResourceLedger::receipts($this->directory, 'operator-'));
        self::assertSame([], ResourceLedger::receipts($this->directory . '/absent'));

        touch($this->directory . '/fail-remove');
        try {
            ResourceLedger::recoverInterrupted([$receipt], $environment, 10);
            self::fail('A resource that is still there was reported as removed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('baander-test-owned', $error->getMessage());
        }
        self::assertFileExists($receipt);
        unlink($this->directory . '/fail-remove');
        ResourceLedger::recoverInterrupted([$receipt], $environment, 10);
        self::assertFileDoesNotExist($receipt);
        self::assertFileDoesNotExist($this->directory . '/resource.json');
        self::assertFileExists($this->directory . '/nested/receipt.json');
    }
    public function testARunThatHasNotEndedKeepsItsReceipt(): void
    {
        $this->ledger()->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $receipt = $this->directory . '/receipt.json';
        $run = FileLock::acquire(ResourceLedger::operationLock($receipt));
        try {
            ResourceLedger::recoverInterrupted([$receipt], getenv(), 10);
            self::fail('The container of a living run was removed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('has not ended', $error->getMessage());
        } finally {
            $run->release();
        }
        self::assertFileExists($receipt);
        self::assertFileExists($this->directory . '/resource.json');
    }
    public function testOnlyTheReceiptsRunningContainersAreReported(): void
    {
        $ledger = $this->ledger();
        self::assertSame([], $ledger->running());
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $ledger->create(ResourceKind::Volume, 'baander-test-volume', []);
        self::assertSame([], $ledger->running());
        $container = json_decode((string) file_get_contents($this->directory . '/resource.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($this->directory . '/resource.json', json_encode([...$container, 'State' => ['Running' => true]], JSON_THROW_ON_ERROR));
        self::assertSame(['baander-test-owned'], $ledger->running());
        unlink($this->directory . '/resource.json');
        self::assertSame([], $ledger->running());
    }
    public function testDaemonChangeAndTransportFailureNeverProveAbsence(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        touch($this->directory . '/wrong-daemon');
        self::assertFalse($ledger->cleanup(10)->successful());
        unlink($this->directory . '/wrong-daemon');
        touch($this->directory . '/inspect-fails');
        self::assertFalse($ledger->cleanup(10)->successful());
        self::assertFileExists($this->directory . '/receipt.json');
        self::assertFileExists($this->directory . '/resource.json');
    }

    public function testUncertainCreateCanBeRecoveredAndOtherResourcesStillCleanUpAfterFailure(): void
    {
        $ledger = $this->ledger();
        touch($this->directory . '/fail-create');
        try {
            $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
            self::fail('Expected uncertain create');
        } catch (\RuntimeException) {
        }
        unlink($this->directory . '/fail-create');
        $ledger->create(ResourceKind::Container, 'baander-test-second', ['image']);
        touch($this->directory . '/fail-remove');
        self::assertFalse($ledger->cleanup(10)->successful());
        self::assertFileExists($this->directory . '/resource.json');
        self::assertFileDoesNotExist($this->directory . '/resource-baander-test-second.json');
        unlink($this->directory . '/fail-remove');
        self::assertTrue($ledger->cleanup(10)->successful());
        self::assertFileDoesNotExist($this->directory . '/resource.json');
    }

    public function testInspectAbsenceNeedsSuccessfulDaemonEnumeration(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        unlink($this->directory . '/resource.json');
        touch($this->directory . '/list-fails');
        self::assertFalse($ledger->cleanup(10)->successful());
        self::assertFileExists($this->directory . '/receipt.json');
        unlink($this->directory . '/list-fails');
        self::assertTrue($ledger->cleanup(10)->successful());
        self::assertFileDoesNotExist($this->directory . '/receipt.json');
    }

    public function testAbsenceEnumerationDoesNotMeasureUnrelatedContainerSnapshots(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $foreign = ['Id' => str_repeat('b', 64), 'Name' => '/baander-unrelated', 'kind' => 'container', 'Config' => ['Labels' => []]];
        file_put_contents($this->directory . '/resource-unrelated.json', json_encode($foreign, JSON_THROW_ON_ERROR));
        touch($this->directory . '/snapshot-size-fails');

        $report = $ledger->cleanup(10);

        self::assertTrue($report->successful(), $report->message());
        self::assertFileDoesNotExist($this->directory . '/resource.json');
        self::assertFileDoesNotExist($this->directory . '/receipt.json');
        $json = file_get_contents($this->directory . '/resource-unrelated.json');
        self::assertSame($foreign, json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $calls = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->directory . '/calls.jsonl', FILE_IGNORE_NEW_LINES));
        $listings = array_filter($calls, static fn(array $call): bool => array_slice($call, 0, 2) === ['container', 'ls']);
        self::assertNotEmpty($listings);
        foreach ($listings as $listing) {
            self::assertContains('--all', $listing);
            self::assertNotContains('--filter', $listing);
        }
    }

    public function testCleanupHasItsOwnBudgetAfterOrdinaryDeadlineExpires(): void
    {
        $this->ledger()->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $environment = array_replace(getenv(), ['RESOURCE_TEST_STATE' => $this->directory]);
        $expired = new Client(new EngineExecutor(new ExecutionContext($environment, deadline: hrtime(true) / 1_000_000_000 - 1)), new Target(dirname(__DIR__, 3) . '/packages/baander-containers/tests/Fixtures/resource-ledger-docker.php', 'unix:///baander.app/docker.sock', 'owned-daemon', null, null), $environment);
        $ledger = new ResourceLedger($this->directory . '/receipt.json', $expired, $environment);
        self::assertTrue($ledger->cleanup(10)->successful());
        self::assertFileDoesNotExist($this->directory . '/resource.json');
        self::assertFileDoesNotExist($this->directory . '/receipt.json');
    }

    public function testCleanupRemovesDependentContainerBeforeItsNetwork(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Network, 'baander-network', []);
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['--network', 'baander-network', 'image']);
        $report = $ledger->cleanup(10);
        self::assertTrue($report->successful(), $report->message());
        self::assertFileDoesNotExist($this->directory . '/resource.json');
        self::assertFileDoesNotExist($this->directory . '/resource-baander-network.json');
        self::assertFileDoesNotExist($this->directory . '/receipt.json');
    }

    public function testBrokenReceiptSymlinkCannotBeReportedAsSuccessfulAbsence(): void
    {
        symlink($this->directory . '/missing-receipt', $this->directory . '/receipt.json');
        self::assertFalse($this->ledger()->cleanup(10)->successful());
        self::assertTrue(is_link($this->directory . '/receipt.json'));
    }

    public function testRenamedOwnedContainerRetainsItsReceiptUntilIdentityIsReconciled(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        $resource = json_decode(file_get_contents($this->directory . '/resource.json'), true, flags: JSON_THROW_ON_ERROR);
        $resource['Name'] = '/baander-renamed';
        file_put_contents($this->directory . '/resource.json', json_encode($resource, JSON_THROW_ON_ERROR));
        $report = $ledger->cleanup(10);
        self::assertFalse($report->successful());
        self::assertFileExists($this->directory . '/receipt.json');
        self::assertFileExists($this->directory . '/resource.json');
        self::assertStringContainsString('ownership does not match', $report->message());
        $resource['Name'] = '/baander-test-owned';
        file_put_contents($this->directory . '/resource.json', json_encode($resource, JSON_THROW_ON_ERROR));
        self::assertTrue($ledger->cleanup(10)->successful());
    }
    public function testSuccessfulBodyFailsOnCleanupAndPrimaryFailureKeepsItsCode(): void
    {
        $ledger = $this->ledger();
        $ledger->create(ResourceKind::Container, 'baander-test-owned', ['image']);
        touch($this->directory . '/fail-remove');
        try {
            $ledger->scoped(static fn(): int => 0, 10);
            self::fail('Expected cleanup failure');
        } catch (\RuntimeException $error) {
            self::assertNotSame(0, $error->getCode());
        }
        try {
            $ledger->scoped(static fn() => throw new \RuntimeException('primary failure', 47), 10);
            self::fail('Expected primary failure');
        } catch (\RuntimeException $error) {
            self::assertSame(47, $error->getCode());
            self::assertStringContainsString('primary failure', $error->getMessage());
            self::assertStringContainsString('cleanup', $error->getMessage());
        }
    }
}
