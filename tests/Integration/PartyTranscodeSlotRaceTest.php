<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartySlotRace;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures/Party/party-slot-race.php';

/**
 * Two members' transcode starts under one party, each in its own transaction on its own
 * connection, meet at the party's advisory lock: the second counts the first's committed playback.
 */
final class PartyTranscodeSlotRaceTest extends TestCase
{
    private string $schema;
    private Connection $observer;
    /** @var list<Connection> */
    private array $connections = [];
    /** @var list<array{process: resource, input: resource, output: resource, errors: resource}> */
    private array $children = [];
    private Uuid $party;
    private PublicId $partyPublicId;
    private Uuid $item;
    private Uuid $video;
    /** @var array{first: array{user: Uuid, session: Uuid, job: Uuid}, second: array{user: Uuid, session: Uuid, job: Uuid}} */
    private array $members;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'party_slot_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartySlotRace::connect('public', 'party-slot-observer');
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FinalSchemaBootstrap::bootstrap($this->observer);
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
            foreach (['input', 'output', 'errors'] as $stream) {
                if (is_resource($child[$stream])) {
                    fclose($child[$stream]);
                }
            }
            proc_close($child['process']);
        }
        foreach ($this->connections as $connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testTwoStartsAtTheLastFreeSlotAdmitExactlyOne(): void
    {
        $outcomes = $this->race(limit: 1);

        self::assertSame(['admitted', 'refused:party_no_stream_free'], $outcomes);
        self::assertSame(1, $this->taggedSessions());
    }

    public function testTwoStartsWithTwoFreeSlotsAreBothAdmitted(): void
    {
        $outcomes = $this->race(limit: 2);

        self::assertSame(['admitted', 'admitted'], $outcomes);
        self::assertSame(2, $this->taggedSessions());
    }

    /**
     * The first member's start takes the party's lock and records its playback; the second's,
     * released meanwhile, must wait for that lock, and runs once the first commits.
     *
     * @return array{string, string} the outcomes of the first and the second start
     */
    private function race(int $limit): array
    {
        $first = PartySlotRace::connect($this->schema, 'party-slot-first');
        $this->connections[] = $first;
        $slots = PartySlotRace::slots($first, $limit);
        $grant = new PartyPlaybackGrant($this->party, $this->partyPublicId, $this->item, $this->video);
        $second = $this->contender($limit, 'party-slot-second-' . $limit);

        $first->beginTransaction();
        $slots->admit($this->members['first']['user'], $this->members['first']['session']->toString(), $grant);
        $slots->record($this->members['first']['session'], $this->members['first']['job'], $grant);
        fwrite($second['input'], "go\n");
        fflush($second['input']);
        $this->awaitAdvisoryWait('party-slot-second-' . $limit, $second['process']);
        $first->commit();

        return ['admitted', $this->outcomeOf($second)];
    }

    /** @return array{process: resource, input: resource, output: resource, errors: resource} */
    private function contender(int $limit, string $application): array
    {
        $errors = tmpfile();
        self::assertIsResource($errors);
        $member = $this->members['second'];
        $process = proc_open(
            [
                PHP_BINARY, dirname(__DIR__) . '/Fixtures/Party/party-slot-race.php', $this->schema, $application, (string) $limit,
                $member['user']->toString(), $this->party->toString(), $this->partyPublicId->toString(), $this->item->toString(),
                $this->video->toString(), $member['session']->toString(), $member['job']->toString(),
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
            $pipes,
        );
        self::assertIsResource($process);
        $contender = ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1], 'errors' => $errors];
        $this->children[] = $contender;
        [$read, $write, $except] = [[$pipes[1]], [], []];
        self::assertSame(1, stream_select($read, $write, $except, 30), 'The contender must finish loading before the first start.');
        if (fgets($pipes[1]) !== "ready\n") {
            rewind($errors);
            self::fail('The contender did not load: ' . stream_get_contents($errors));
        }

        return $contender;
    }

    /** @param resource $process */
    private function awaitAdvisoryWait(string $application, $process): void
    {
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $waiting = (int) $this->observer->fetchOne(
                "SELECT count(*) FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND wait_event = 'advisory'",
                ['name' => $application],
            );
            if ($waiting === 1) {
                return;
            }
            usleep(1000);
        }
        self::fail('The second start must wait for the party\'s lock.');
    }

    /** @param array{process: resource, input: resource, output: resource, errors: resource} $contender */
    private function outcomeOf(array $contender): string
    {
        fclose($contender['input']);
        [$read, $write, $except] = [[$contender['output']], [], []];
        self::assertSame(1, stream_select($read, $write, $except, 15), 'The released contender must finish.');
        $outcome = (string) stream_get_contents($contender['output']);
        rewind($contender['errors']);
        self::assertSame('', (string) stream_get_contents($contender['errors']));

        return $outcome;
    }

    private function taggedSessions(): int
    {
        return (int) $this->observer->fetchOne('SELECT count(*) FROM transcode_sessions WHERE party_id = :party', ['party' => $this->party->toString()]);
    }

    /**
     * A watch party whose current item is a video, with the host and two live members, each member
     * holding an active transcode session of the video not yet recorded for the party. A session's
     * job carries the session's ID as its request ID.
     */
    private function seed(): void
    {
        $users = ['host' => Uuid::generate(), 'first' => Uuid::generate(), 'second' => Uuid::generate()];
        foreach ($users as $name => $user) {
            $this->observer->executeStatement(
                'INSERT INTO users (id, public_id, name, created_at, updated_at) VALUES (:id, :public, :name, clock_timestamp(), clock_timestamp())',
                ['id' => $user->toString(), 'public' => new PublicId()->toString(), 'name' => ucfirst($name)],
            );
        }
        $this->video = Uuid::generate();
        $this->observer->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (:id, :public, '/race/film.mkv', 'race', clock_timestamp(), clock_timestamp())",
            ['id' => $this->video->toString(), 'public' => new PublicId()->toString()],
        );
        [$this->party, $this->partyPublicId, $this->item] = [Uuid::generate(), new PublicId(), Uuid::generate()];
        $this->observer->executeStatement(
            'INSERT INTO party_sessions (id, public_id, host_user_id, max_members, created_at, updated_at, kind, control_shared, wait_for_everyone, play_state, anchor_position, revision, ended_by_administrator)'
            . " VALUES (:id, :public, :host, 10, clock_timestamp(), clock_timestamp(), 'watch_party', false, false, 'paused', 0, 0, false)",
            ['id' => $this->party->toString(), 'public' => $this->partyPublicId->toString(), 'host' => $users['host']->toString()],
        );
        $this->observer->executeStatement(
            'INSERT INTO party_items (id, session_id, position, media_kind, video_id, state, added_at, public_id, title)'
            . " VALUES (:id, :party, 0, 'video', :video, 'queued', clock_timestamp(), :public, 'Race film')",
            ['id' => $this->item->toString(), 'party' => $this->party->toString(), 'video' => $this->video->toString(), 'public' => new PublicId()->toString()],
        );
        $this->observer->executeStatement('UPDATE party_sessions SET current_item_id = :item WHERE id = :party', ['item' => $this->item->toString(), 'party' => $this->party->toString()]);
        foreach ($users as $user) {
            $this->observer->executeStatement(
                'INSERT INTO party_participants (id, public_id, session_id, user_id, joined_at, member_state, updated_at, item_loaded, hold_used)'
                . " VALUES (:id, :public, :party, :user, clock_timestamp(), 'following', clock_timestamp(), false, false)",
                ['id' => Uuid::generate()->toString(), 'public' => new PublicId()->toString(), 'party' => $this->party->toString(), 'user' => $user->toString()],
            );
        }
        $this->members = ['first' => $this->playback($users['first']), 'second' => $this->playback($users['second'])];
    }

    /** @return array{user: Uuid, session: Uuid, job: Uuid} */
    private function playback(Uuid $user): array
    {
        [$session, $job] = [Uuid::generate(), Uuid::generate()];
        $this->observer->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:id, :public, :video, '720p', :user, :request, clock_timestamp(), clock_timestamp())",
            ['id' => $job->toString(), 'public' => new PublicId()->toString(), 'video' => $this->video->toString(), 'user' => $user->toString(), 'request' => $session->toString()],
        );
        $this->observer->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:id, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp())",
            ['id' => $session->toString(), 'public' => new PublicId()->toString(), 'user' => $user->toString(), 'job' => $job->toString(), 'video' => $this->video->toString()],
        );

        return ['user' => $user, 'session' => $session, 'job' => $job];
    }
}
