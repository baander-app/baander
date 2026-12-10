<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\WorkerDefinition;
use App\Shared\Infrastructure\Worker\WorkerRoles;
use Baander\Core\EnvironmentVariable;
use PHPUnit\Framework\TestCase;

final class WorkerRolesTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(EnvironmentVariable::BAANDER_WORKER_ROLES);
        parent::tearDown();
    }

    public function testAProcessReadsTheRolesItWasLaunchedWith(): void
    {
        putenv(EnvironmentVariable::BAANDER_WORKER_ROLES . '=' . WorkerRoles::encode([WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA]));
        self::assertSame(['relay', 'scheduler', 'media'], WorkerRoles::fromEnvironment());
        self::assertTrue(WorkerRoles::includes(WorkerRoles::SCHEDULER));
        self::assertFalse(WorkerRoles::includes(WorkerRoles::AUTOSCALER));
    }

    public function testAnUnsetOrMalformedVariableGrantsNoRole(): void
    {
        putenv(EnvironmentVariable::BAANDER_WORKER_ROLES);
        self::assertSame([], WorkerRoles::fromEnvironment());
        foreach (['', 'relay,', 'relay,relay', 'relay scheduler', 'a,b,c,d,e', ',scheduler'] as $raw) {
            putenv(EnvironmentVariable::BAANDER_WORKER_ROLES . '=' . $raw);
            self::assertSame([], WorkerRoles::fromEnvironment(), $raw);
            self::assertFalse(WorkerRoles::includes(WorkerRoles::SCHEDULER), $raw);
        }
    }

    public function testEncodingRejectsAnEmptyRepeatedOrMalformedList(): void
    {
        foreach ([[], ['relay', 'relay'], ['relay,scheduler'], ['a', 'b', 'c', 'd', 'e'], ['1relay']] as $roles) {
            try {
                WorkerRoles::encode($roles);
                self::fail('Encoded ' . json_encode($roles));
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Worker roles require 1 to 4 distinct names shaped like worker IDs.', $error->getMessage());
            }
        }
    }

    public function testADefinitionRunsTheRoleItsIdNamesUnlessGivenRoles(): void
    {
        $directory = dirname(__DIR__, 5);
        self::assertSame(['relay'], new WorkerDefinition('relay', ['php'], $directory)->roles);
        self::assertSame(['consumer'], new WorkerDefinition('consumer-0', ['php'], $directory, roles: ['consumer'])->roles);
        $this->expectException(\InvalidArgumentException::class);
        new WorkerDefinition('consumer-0', ['php'], $directory, roles: []);
    }
}
