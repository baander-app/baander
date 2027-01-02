<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;

/**
 * Members who use one web worker at the same time. They run in a child process: in overlapping-members.php each query
 * lets the others run, in waiting-members.php only the waits for other servers do.
 */
final class OverlappingMembersTest extends TestCase
{
    private const array MEMBERS = ['Ove Sprogøe', 'Bodil Udsen', 'Dirch Passer', 'Lily Broberg'];

    /** @use WebWorkerWithTwoConnections<OverlappingRequestsKernel> */
    use WebWorkerWithTwoConnections {
        tearDown as private closeWebWorker;
    }

    /** @var list<string> */
    private array $memberIds = [];
    /** @var list<string> */
    private array $jobIds = [];

    protected function tearDown(): void
    {
        if (isset($this->manager)) {
            $connection = $this->manager->getConnection();
            $connection->executeStatement('DELETE FROM users WHERE id IN (?)', [$this->memberIds], [ArrayParameterType::STRING]);
            $connection->executeStatement('DELETE FROM scheduler_occurrences WHERE job_id IN (?)', [$this->jobIds], [ArrayParameterType::STRING]);
            $connection->executeStatement('DELETE FROM scheduled_jobs WHERE id IN (?)', [$this->jobIds], [ArrayParameterType::STRING]);
        }
        $this->closeWebWorker();
    }

    private function kernel(string $directory, string $databaseUrl): OverlappingRequestsKernel
    {
        return new OverlappingRequestsKernel($directory, $databaseUrl);
    }

    public function testEachMemberGetsTheirOwnAnswersAndEachJobStartedByHandIsRecorded(): void
    {
        self::assertSame(['wrong' => [], 'recorded' => 8, 'connections' => 1], $this->overlap('pooled'));
    }

    public function testASharedTokenStorageMixesTheMembersUp(): void
    {
        self::assertNotSame([], $this->overlap('shared')['wrong']);
    }

    public function testAMemberIsServedWhileOthersWaitForOtherServers(): void
    {
        // Only an administrator searches for lyrics.
        $this->writeMembers(administrator: 'Dirch Passer');
        $answers = $this->probe('waiting-members.php', slots: 3);

        self::assertSame(['/api/auth/me', 200], $answers[0]);
        self::assertSame([200, 200, 200, 200], array_column($answers, 1));
    }

    public function testRequestsToOtherServersOverlapOnEachHttpTransport(): void
    {
        $transports = $this->probe('overlapping-http.php', slots: 3);

        self::assertSame(['baander.provider_http_transport', 'http_client'], array_keys($transports));
        foreach ($transports as $name => $transport) {
            self::assertSame(['1', '2', '3'], $transport['answers'], $name);
            self::assertLessThan(1.2, $transport['seconds'], $name . ' sends one request after the other, each of which takes half a second.');
        }
    }

    /** @return array{wrong: list<string>, recorded: int, connections: int} */
    private function overlap(string $variant): array
    {
        $this->writeMembers();
        $jobs = array_map($this->job(...), range(1, 8));
        file_put_contents($this->directory . '/jobs.json', json_encode($jobs, JSON_THROW_ON_ERROR));

        return $this->probe('overlapping-members.php', 4, $variant);
    }

    private function writeMembers(?string $administrator = null): void
    {
        $this->openLibrary(LibraryType::Music);
        $members = array_map(fn (string $name): array => $this->member($name, $name === $administrator ? ['ROLE_ADMIN'] : []), self::MEMBERS);
        file_put_contents($this->directory . '/members.json', json_encode($members, JSON_THROW_ON_ERROR));
    }

    /** @return array<array-key, mixed> what the script prints */
    private function probe(string $script, int $slots, string ...$arguments): array
    {
        $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Swoole/' . $script, $this->directory, ...array_values($arguments)]);
        $probe->setEnv([...$probe->getEnv(), 'BAANDER_DEPLOYMENT_PROFILE' => new DeploymentProfile(doctrinePoolSlots: $slots)->toJson()]);
        YieldingQueries::demandOf($probe);
        $probe->setTimeout(180);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $roles
     * @return array{id: string, key: string, token: string}
     */
    private function member(string $name, array $roles): array
    {
        $member = new UserEntity(new PublicId(), $name, 'member-' . bin2hex(random_bytes(8)) . '@baander.app', 'test-only-unused-password');
        $member->markEmailAsVerified();
        $member->setRoles($roles);
        $this->manager->persist($member);
        $this->manager->flush();
        $this->memberIds[] = $member->getId()->toString();
        [$key, $token] = $this->signIn($member);

        return ['id' => $member->getPublicId()->toString(), 'key' => $key, 'token' => $token];
    }

    private function job(int $number): string
    {
        $id = Uuid::v7()->toString();
        $this->manager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO scheduled_jobs (public_id, id, revision, name, expression, job_type, command, status, parameters, created_at, updated_at, next_run_at, run_count)
                VALUES (substr(md5(random()::text), 1, 21), :id, :revision, :name, '0 4 * * *', 'console', 'app:manual-fixture', 'active', '{}', clock_timestamp(), clock_timestamp(), clock_timestamp() + INTERVAL '1 hour', 0)
                SQL,
            ['id' => $id, 'revision' => Uuid::v7()->toString(), 'name' => 'By hand ' . $number . ' ' . $id],
        );

        return $this->jobIds[] = $id;
    }
}
