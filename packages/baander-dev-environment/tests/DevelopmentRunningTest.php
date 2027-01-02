<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Deployment\Observability\LogCollection;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentRunningTest extends TestCase
{
    /** @param list<array<string,mixed>> $containers */
    private function observe(array $containers, string $kind = 'persistent'): bool
    {
        return $this->missing($containers, $kind) === [];
    }

    /**
     * @param list<array<string,mixed>> $containers
     * @return array<string,string>|null
     */
    private function missing(array $containers, string $kind = 'persistent'): ?array
    {
        $runner = new class ($containers) extends DevelopmentCommandExecutor {
            /** @param list<array<string,mixed>> $containers */
            public function __construct(private readonly array $containers) {}
            public function execute(
                array $arguments,
                ?string $cwd = null,
                ?array $env = null,
                ?string $input = null,
                ?float $timeout = 120,
                bool $check = true,
                ?string $logPath = null,
                bool $interactive = false,
            ): ProcessResult {
                $output = in_array('info', $arguments, true) ? '{"ID":"daemon"}' : (in_array('inspect', $arguments, true)
                    ? json_encode($this->containers, JSON_THROW_ON_ERROR) : implode("\n", array_keys($this->containers)));
                return new ProcessResult(0, null, false, false, $output, '', 0);
            }
        };
        $compose = tempnam(sys_get_temp_dir(), 'baander-running-');
        file_put_contents($compose, json_encode(['services' => ['log-agent' => ['image' => 'owned'], LogCollection::PROXY_SERVICE => ['image' => 'owned']]], JSON_THROW_ON_ERROR));
        try {
            return new ComposeRuntime(new InstanceStateStore('/tmp/baander-unused'), $runner)->missing([
                'project' => 'owned',
                'kind' => $kind,
                'docker' => DevelopmentCommandExecutor::target('fake', 'owned', 'daemon'),
                'compose_file' => $compose,
            ]);
        } finally {
            unlink($compose);
        }
    }

    /** @return list<array<string,mixed>> */
    private function containers(): array
    {
        return array_map(
            static fn(string $role): array => [
                'Config' => ['Labels' => ['com.docker.compose.project' => 'owned', 'com.docker.compose.service' => $role]],
                'State' => ['Running' => true, 'Health' => ['Status' => 'unhealthy']],
            ],
            ['app', 'nginx', 'postgres', 'redis', 'log-agent', LogCollection::PROXY_SERVICE, 'vite'],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function staleTopologies(): iterable
    {
        yield 'no collector' => ['{"services":{"app":{"image":"retained-application"}}}'];
        yield 'collector without its Docker proxy' => ['{"services":{"app":{"image":"retained-application"},"log-agent":{"image":"retained-collector"}}}'];
    }

    #[DataProvider('staleTopologies')]
    public function testSavedComposeWithoutCollectorRequestsReactivationBeforeSelectingNewService(string $topology): void
    {
        $runner = new class extends DevelopmentCommandExecutor {
            public function execute(
                array $arguments,
                ?string $cwd = null,
                ?array $env = null,
                ?string $input = null,
                ?float $timeout = 120,
                bool $check = true,
                ?string $logPath = null,
                bool $interactive = false,
            ): ProcessResult {
                Assert::assertNotContains('compose', $arguments, 'A stale topology must be rendered before selecting new services.');
                return new ProcessResult(0, null, false, false, '{"ID":"daemon"}', '', 0);
            }
        };
        $compose = tempnam(sys_get_temp_dir(), 'baander-running-');
        file_put_contents($compose, $topology);
        try {
            self::assertFalse(new ComposeRuntime(new InstanceStateStore('/tmp/baander-unused'), $runner)->running([
                'project' => 'owned', 'kind' => 'preview',
                'docker' => DevelopmentCommandExecutor::target('fake', 'owned', 'daemon'), 'compose_file' => $compose,
            ]));
        } finally {
            unlink($compose);
        }
    }

    public function testRunningContainersAreNotRestartedForUnhealthyFunctionalStatus(): void
    {
        self::assertTrue($this->observe($this->containers(), 'preview'));
        array_slice($this->containers(), 0, 6) |> $this->observe(...) |> self::assertTrue(...);
    }

    public function testMissingOrStoppedContainersAreObserved(): void
    {
        self::assertFalse($this->observe([]));
        foreach (array_keys($this->containers()) as $index) {
            $missing = $this->containers();
            array_splice($missing, $index, 1);
            self::assertFalse($this->observe($missing, 'preview'));
            $stopped = $this->containers();
            $stopped[$index]['State']['Running'] = false;
            self::assertFalse($this->observe($stopped, 'preview'));
        }
    }

    /** What an outage left is all that explains it, and the containers are gone once it is mended. */
    public function testEachMissingServiceIsNamedWithItsEnding(): void
    {
        $containers = array_slice($this->containers(), 0, 6);
        $containers[0]['State'] = ['Running' => false, 'Status' => 'exited', 'ExitCode' => 137, 'OOMKilled' => true, 'FinishedAt' => '2027-01-02T13:07:22.320123456Z'];
        $containers[2]['State'] = ['Running' => false, 'Status' => 'created', 'ExitCode' => 0, 'FinishedAt' => '0001-01-01T00:00:00Z'];
        unset($containers[3]);
        self::assertSame([
            'app' => 'it ended at ' . date(DATE_ATOM, 1798895242) . ' with status 137, out of memory',
            'postgres' => 'it was never started',
            'redis' => 'its container is gone',
        ], array_values($containers) |> $this->missing(...));
    }

    public function testWrongOwnerDuplicateAndNonBooleanStateAreRefused(): void
    {
        foreach (['owner', 'duplicate', 'state'] as $case) {
            $containers = $this->containers();
            if ($case === 'owner') {
                $containers[0]['Config']['Labels']['com.docker.compose.project'] = 'other';
            } elseif ($case === 'duplicate') {
                $containers[0]['Config']['Labels']['com.docker.compose.service'] = 'nginx';
            } else {
                $containers[0]['State']['Running'] = 'true';
            }
            try {
                $this->observe($containers, 'preview');
                self::fail('Expected invalid observation refusal');
            } catch (WorkflowError $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
