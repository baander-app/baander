<?php

declare(strict_types=1);

use App\Auth\Domain\Event\UserRegistered;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Kernel;
use App\Notification\Infrastructure\Doctrine\Entity\NotificationPreferenceEntity;
use App\Scheduler\Application\Command\ExecuteScheduledOccurrenceCommand;
use App\Scheduler\Infrastructure\Doctrine\DoctrineSchedulerManualOccurrenceRecorder;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Event\OutboxRelayLoop;
use App\Shared\Infrastructure\Worker\DeploymentContainer;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentRetirement;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use App\Tests\Fixtures\Messaging\MessageCodecFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Symfony\Component\Messenger\Envelope;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once __DIR__ . '/../Messaging/MessageCodecFactory.php';

/** @param list<string> $expected
 * @return array{expected:list<string>,observed:list<string>,missing:list<string>}
 */
function workerConsumerReadiness(array $expected, mixed $consumers): array
{
    $observed = [];
    if (is_array($consumers)) {
        $observed = array_column($consumers, 'name')
            |> (static fn(array $names): array => array_filter($names, is_string(...)))
            |> array_values(...);
    }
    $missing = array_diff($expected, $observed) |> array_values(...);
    return ['expected' => $expected, 'observed' => $observed, 'missing' => $missing];
}

$arguments = $_SERVER['argv'] ?? [];
if (!is_array($arguments)) {
    throw new RuntimeException('Invalid isolated worker command arguments.');
}
[$script, $mode, $namespace, $bootId] = $arguments + [null, null, null, null];
if ($mode === 'consumer-readiness') {
    $expected = json_decode($namespace, true, flags: JSON_THROW_ON_ERROR);
    $consumers = json_decode($bootId, true, flags: JSON_THROW_ON_ERROR);
    $evidence = workerConsumerReadiness($expected, $consumers);
    echo json_encode($evidence, JSON_THROW_ON_ERROR) . "\n";
    exit($evidence['missing'] === [] ? 0 : 1);
}
$allowedModes = [
    'reserve-pair',
    'claim-unit',
    'register-unit',
    'start-unit',
    'lease-ready',
    'prepare-consumer-ack',
    'pause-installed-schedules',
    'hold-consumer-ack',
    'release-consumer-ack',
    'verify-consumer-ack-blocked',
    'verify-consumer-ack-contained',
    'verify-consumer-ack-recovered',
    'age-consumer-ack-pending',
    'kill-consumer-before-ack',
    'hold-relay-delivery-ack',
    'release-relay-delivery-ack',
    'verify-delivery-ack-blocked',
    'verify-delivery-ack-contained',
    'verify-delivery-ack-recovered',
    'kill-relay-after-send',
    'hold-relay-projection',
    'release-relay-projection',
    'verify-projection-blocked',
    'verify-projection-contained',
    'kill-relay-projecting',
    'hold-relay-claim',
    'release-relay-claim',
    'verify-claim-blocked',
    'verify-claim-contained',
    'verify-claim-recovered',
    'kill-relay-claimed',
    'ready',
    'ready-recovered',
    'readiness-observation',
    'kill-consumer',
    'kill-scheduler',
    'reserved',
    'expire',
    'retire',
    'seed-outbox',
    'verify-outbox',
    'replay-outbox',
    'seed-scheduler',
    'verify-scheduler',
    'replay-scheduler',
];

if (
    !in_array($mode, $allowedModes, true)
    || !is_string($namespace)
    || !is_string($bootId)
) {
    throw new RuntimeException('Invalid isolated worker check request.');
}
DeploymentLease::validateIdentity($namespace, $bootId);
$url = getenv('DATABASE_URL');
if (!$url) {
    throw new RuntimeException('Disposable DATABASE_URL is required.');
}
$db = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
if (in_array($mode, ['reserve-pair', 'claim-unit', 'register-unit', 'start-unit'], true)) {
    $inventory = new DoctrineDeploymentInventory($db);
    $daemon = 'baander.app:command-drill';
    if ($mode === 'reserve-pair') {
        $controlRecipe = hash('sha256', 'control:2944:129:cpu0');
        $executionRecipe = hash('sha256', 'execution:4480:256:cpu1,2:console320');
        $accepted = $inventory->reserveBoot($namespace, $bootId, hash('xxh3', $controlRecipe . $executionRecipe), new DeploymentProfile()->fingerprint(), $daemon, $controlRecipe, $executionRecipe);
    } else {
        $unit = DeploymentUnit::from($arguments[4] ?? '');
        if ($mode === 'claim-unit') {
            $accepted = $inventory->claimCreate($namespace, $bootId, $unit);
        } else {
            $binding = new DeploymentContainer($namespace, $bootId, $daemon, $arguments[5] ?? '', $unit);
            $accepted = $mode === 'register-unit' ? $inventory->register($binding) : $inventory->claimStart($binding);
        }
    }
    if (!$accepted) {
        throw new RuntimeException('Paired deployment journal transition denied: ' . $mode);
    }
    exit(0);
}
if ($mode === 'prepare-consumer-ack') {
    $db->executeStatement(<<<'SQL'
        CREATE TABLE worker_command_consumer_ack_gate (
            id boolean PRIMARY KEY CHECK (id),
            armed boolean NOT NULL DEFAULT false,
            occurrence_id uuid,
            message_id text,
            arrivals integer NOT NULL DEFAULT 0
        )
        SQL);
    $db->executeStatement('INSERT INTO worker_command_consumer_ack_gate (id) VALUES (true)');
    exit(0);
}
if ($mode === 'pause-installed-schedules') {
    // The migrations install active schedules, such as the album match queue's ten-minute
    // recovery. One that falls due while a drill pair runs adds its own occurrence, stream entry
    // and execution, and the scheduler checks count every one of them.
    $db->executeStatement("UPDATE scheduled_jobs SET status = 'paused' WHERE status = 'active'");
    exit(0);
}
if ($mode === 'hold-consumer-ack') {
    $db->executeQuery('SELECT pg_advisory_lock(87365024)')->free();
    $db->executeStatement('UPDATE worker_command_consumer_ack_gate SET armed = true WHERE id = true');
    echo "Consumer acknowledgement gate armed.\n";
    flush();
    $db->executeQuery('SELECT pg_sleep(120)')->free();
    throw new RuntimeException('Consumer acknowledgement gate exceeded its bounded lifetime.');
}
if ($mode === 'release-consumer-ack') {
    $db->executeStatement('UPDATE worker_command_consumer_ack_gate SET armed = false WHERE id = true');
    exit(0);
}
$consumerAckModes = [
    'verify-consumer-ack-blocked',
    'verify-consumer-ack-contained',
    'verify-consumer-ack-recovered',
    'age-consumer-ack-pending',
    'kill-consumer-before-ack',
];

if (in_array($mode, $consumerAckModes, true)) {
    $execution = $db->fetchAssociative(<<<'SQL'
        SELECT o.id, e.attempt_id, e.returned_at, e.deployment_namespace,
            e.deployment_boot_id, e.deployment_epoch, j.run_count, j.last_result
        FROM scheduler_occurrences o
        JOIN scheduler_occurrence_executions e ON e.occurrence_id = o.id
        JOIN scheduled_jobs j ON j.id = o.job_id
        WHERE o.origin = 'manual' AND o.command = 'app:transcode:cache-sweep'
            AND o.dispatched_at IS NOT NULL AND j.last_error IS NULL
        SQL);
    $gate = $db->fetchAssociative('SELECT occurrence_id, message_id, arrivals FROM worker_command_consumer_ack_gate WHERE id = true');
    if (
        $execution === false
        || $gate === false
        || $execution['returned_at'] === null
        || $execution['deployment_namespace'] !== $namespace
        || $execution['deployment_boot_id'] !== $bootId
        || (int) $execution['deployment_epoch'] !== 1
        || (int) $execution['run_count'] !== 1
        || !str_contains($execution['last_result'] ?? '', 'DRY RUN')
        || $gate['occurrence_id'] !== $execution['id']
        || (int) $db->fetchOne('SELECT count(*) FROM scheduler_occurrence_executions') !== 1
    ) {
        throw new RuntimeException(
            'Real scheduled effects and one returned execution receipt must be committed before Redis ACK.',
        );
    }
    $redis = new Redis();
    $redis->connect('redis', 6379, 1.0);
    $redis->auth(['default', '6706af0164f758b3cf2c9fe7d5446dbb']);
    $pending = $redis->xPending('scheduler_occurrences', 'baander', '-', '+', 2);
    $waiting = (int) $db->fetchOne(<<<'SQL'
        SELECT count(*) FROM pg_locks
        WHERE locktype = 'advisory' AND classid = 0 AND objid = 87365024 AND NOT granted
        SQL);
    if ($mode === 'verify-consumer-ack-recovered') {
        $snapshot = json_decode($arguments[4] ?? '', true, 512, JSON_THROW_ON_ERROR);
        if (
            $snapshot['execution'] !== $execution
            || $snapshot['messageId'] !== $gate['message_id']
            || (int) $gate['arrivals'] !== 2
            || $waiting !== 0
            || $pending !== []
            || $redis->xLen('scheduler_occurrences') !== 0
            || $redis->zCard('scheduler_occurrences__queue') !== 0
            || (int) $db->fetchOne('SELECT count(*) FROM failed_messages') !== 0
        ) {
            throw new RuntimeException(
                'The original pending Redis entry must replay and ACK with no second execution or changed returned receipt.',
            );
        }
        echo "Original Redis entry redelivered and acknowledged; committed receipt and run_count stayed unchanged.\n";
        exit(0);
    }
    if (
        !is_array($pending)
        || count($pending) !== 1
        || $pending[0][0] !== $gate['message_id']
        || (int) $gate['arrivals'] !== 1
        || $redis->xLen('scheduler_occurrences') !== 1
    ) {
        throw new RuntimeException(
            'One original Redis entry must remain pending after the handler committed exactly one execution.',
        );
    }
    $snapshot = ['execution' => $execution, 'messageId' => $pending[0][0], 'consumer' => $pending[0][1]];
    if (in_array($mode, ['verify-consumer-ack-contained', 'age-consumer-ack-pending'], true)) {
        $original = json_decode($arguments[4] ?? '', true, 512, JSON_THROW_ON_ERROR);
        if ($waiting !== 0 || $original !== $snapshot) {
            throw new RuntimeException(
                'Consumer containment must preserve the original pending entry and committed execution receipt.',
            );
        }
        if ($mode === 'age-consumer-ack-pending') {
            // Advance only this disposable pending entry's idle age. The real
            // consumer still uses the production one-hour redelivery threshold.
            $claimed = $redis->rawCommand(
                'XCLAIM', 'scheduler_occurrences', 'baander', $pending[0][1],
                '0', $pending[0][0], 'IDLE', '3600001', 'JUSTID',
            );
            if ($claimed !== [$pending[0][0]]) {
                throw new RuntimeException(
                    'Could not age the exact pending fixture entry for bounded production redelivery.',
                );
            }
            echo "Aged only the original disposable pending entry past the production redelivery threshold.\n";
        } else {
            echo "Committed handler effects and original unacknowledged Redis entry survived supervised consumer SIGKILL.\n";
        }
        exit(0);
    }
    if ($waiting !== 1) {
        throw new RuntimeException('Consumer has not reached WorkerMessageHandledEvent before Redis XACK.');
    }
    if ($mode === 'verify-consumer-ack-blocked') {
        echo json_encode($snapshot, JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
}

// This gate belongs only to the disposable database. The initial claim commits
// before the next UPDATE (renewLease) blocks, so SIGKILL cannot roll the claim back.
if ($mode === 'hold-relay-claim') {
    $db->executeQuery('SELECT pg_advisory_lock(87365021)')->free();
    $db->executeStatement(<<<'SQL'
        CREATE FUNCTION worker_command_claim_gate() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF OLD.lease_token IS NOT NULL AND NEW.lease_token = OLD.lease_token AND NEW.relayed_at IS NULL THEN
                PERFORM pg_advisory_xact_lock(87365021);
            END IF;
            RETURN NEW;
        END;
        $$
        SQL);
    $db->executeStatement('CREATE TRIGGER worker_command_claim_gate BEFORE UPDATE ON domain_event_outbox FOR EACH ROW EXECUTE FUNCTION worker_command_claim_gate()');
    echo "Claim gate armed.\n";
    flush();
    $db->executeQuery('SELECT pg_sleep(120)')->free();
    throw new RuntimeException('Claim gate exceeded its bounded lifetime.');
}
if ($mode === 'release-relay-claim') {
    $db->executeStatement('DROP TRIGGER worker_command_claim_gate ON domain_event_outbox');
    $db->executeStatement('DROP FUNCTION worker_command_claim_gate()');
    echo "Disposable claim gate removed.\n";
    exit(0);
}

// Redis accepts the message before markRelayed updates the delivery intent.
// Freeze only that acknowledgement, leaving accepted transport work durable.
if ($mode === 'hold-relay-delivery-ack') {
    $db->executeQuery('SELECT pg_advisory_lock(87365023)')->free();
    $db->executeStatement(<<<'SQL'
        CREATE FUNCTION worker_command_delivery_ack_gate() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF OLD.relayed_at IS NULL AND NEW.relayed_at IS NOT NULL THEN
                PERFORM pg_advisory_xact_lock(87365023);
            END IF;
            RETURN NEW;
        END;
        $$
        SQL);
    $db->executeStatement(<<<'SQL'
        CREATE TRIGGER worker_command_delivery_ack_gate
        BEFORE UPDATE ON domain_event_outbox_delivery
        FOR EACH ROW EXECUTE FUNCTION worker_command_delivery_ack_gate()
        SQL);
    echo "Delivery acknowledgement gate armed.\n";
    flush();
    $db->executeQuery('SELECT pg_sleep(120)')->free();
    throw new RuntimeException('Delivery acknowledgement gate exceeded its bounded lifetime.');
}
if ($mode === 'release-relay-delivery-ack') {
    $db->executeStatement('DROP TRIGGER worker_command_delivery_ack_gate ON domain_event_outbox_delivery');
    $db->executeStatement('DROP FUNCTION worker_command_delivery_ack_gate()');
    echo "Disposable delivery acknowledgement gate removed.\n";
    exit(0);
}
$deliveryAckModes = [
    'verify-delivery-ack-blocked',
    'verify-delivery-ack-contained',
    'verify-delivery-ack-recovered',
    'kill-relay-after-send',
];

if (in_array($mode, $deliveryAckModes, true)) {
    // The seeded event has two delivery intents. The split relay claims both in one batch before
    // it sends the first; control-loops' hosted relay claims one intent per pass, so only the
    // intent whose acknowledgement blocks is leased, and a restarted relay may hand off and
    // acknowledge the unclaimed one while that lease holds. Redis therefore holds the one
    // uncertain handoff plus one envelope per acknowledged intent.
    $claimedIntents = DeploymentProfile::fromEnvironment()->isCompact() ? min(2, OutboxRelayLoop::BATCH_SIZE) : 2;
    $acknowledgedIntents = (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_delivery WHERE relayed_at IS NOT NULL');
    $deliveryClaims = $db->fetchAllAssociative(<<<'SQL'
        SELECT id, lease_token, lease_until FROM domain_event_outbox_delivery
        WHERE relayed_at IS NULL AND lease_token IS NOT NULL AND lease_until > clock_timestamp()
            AND attempts = 0 AND next_attempt_at IS NULL AND dead_lettered_at IS NULL
        ORDER BY id
        SQL);
    $redis = new Redis();
    $redis->connect('redis', 6379, 1.0);
    $redis->auth(['default', '6706af0164f758b3cf2c9fe7d5446dbb']);
    $stream = $redis->xInfo('STREAM', 'messages');
    $entriesAdded = is_array($stream) ? ($stream['entries-added'] ?? null) : null;
    if ($mode === 'verify-delivery-ack-recovered') {
        $originalClaims = json_decode($arguments[4] ?? '', true, 512, JSON_THROW_ON_ERROR);
        if (
            !is_array($originalClaims)
            || count($originalClaims) !== $claimedIntents
            || $entriesAdded !== 3
        ) {
            throw new RuntimeException(
                'Recovery must accept three Redis envelopes for two intents, including the uncertain-send replay.',
            );
        }
        foreach ($originalClaims as $claim) {
            $recovered = (int) $db->fetchOne(<<<'SQL'
                SELECT count(*) FROM domain_event_outbox_delivery
                WHERE id = :id AND relayed_at >= CAST(:expiry AS timestamptz)
                    AND lease_token IS NULL AND lease_until IS NULL
                    AND attempts = 0 AND dead_lettered_at IS NULL
                SQL, ['id' => $claim['id'], 'expiry' => $claim['lease_until']]);
            if ($recovered !== 1) {
                throw new RuntimeException(
                    'Every interrupted delivery intent must recover after its unchanged lease naturally expires.',
                );
            }
        }
        echo 'Recovered ' . $claimedIntents . " leased intent(s) after natural expiry; Redis accepted the uncertain handoff again (three envelopes for two intents).\n";
        exit(0);
    }
    if (
        count($deliveryClaims) !== $claimedIntents
        || $entriesAdded !== 1 + $acknowledgedIntents
        || (int) $db->fetchOne('SELECT count(*) FROM notifications') !== 1
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_receipt') !== 1
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox WHERE relayed_at IS NOT NULL') !== 1
    ) {
        throw new RuntimeException(
            'Redis must hold one uncertain handoff plus one per acknowledged intent while ' . $claimedIntents . ' claimed intent(s) stay leased and projections stay committed.',
        );
    }
    $acknowledging = (int) $db->fetchOne(<<<'SQL'
        SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
        WHERE l.locktype = 'advisory' AND l.classid = 0 AND l.objid = 87365023
            AND NOT l.granted AND a.query LIKE 'UPDATE domain_event_outbox_delivery SET relayed_at%'
        SQL);
    if ($mode === 'verify-delivery-ack-contained') {
        $originalClaims = json_decode($arguments[4] ?? '', true, 512, JSON_THROW_ON_ERROR);
        if ($acknowledging !== 0 || $originalClaims !== $deliveryClaims) {
            throw new RuntimeException('Contained relay must preserve the original delivery leases and the accepted Redis handoff.');
        }
        echo "Accepted Redis handoff survived relay containment; the original intent leases remain unchanged.\n";
        exit(0);
    }
    if ($acknowledging !== 1) {
        throw new RuntimeException('Relay has not reached the post-send delivery acknowledgement boundary.');
    }
    if ($mode === 'verify-delivery-ack-blocked') {
        echo json_encode($deliveryClaims, JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
}

// Block the ORM flush inside the receipt/projection transaction. A killed relay
// must roll back both the uncommitted receipt and every projection effect.
if ($mode === 'hold-relay-projection') {
    $db->executeQuery('SELECT pg_advisory_lock(87365022)')->free();
    $db->executeStatement(<<<'SQL'
        CREATE FUNCTION worker_command_projection_gate() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM pg_advisory_xact_lock(87365022);
            RETURN NEW;
        END;
        $$
        SQL);
    $db->executeStatement(<<<'SQL'
        CREATE TRIGGER worker_command_projection_gate
        BEFORE INSERT ON notifications
        FOR EACH ROW EXECUTE FUNCTION worker_command_projection_gate()
        SQL);
    echo "Projection gate armed.\n";
    flush();
    $db->executeQuery('SELECT pg_sleep(120)')->free();
    throw new RuntimeException('Projection gate exceeded its bounded lifetime.');
}
if ($mode === 'release-relay-projection') {
    $db->executeStatement('DROP TRIGGER worker_command_projection_gate ON notifications');
    $db->executeStatement('DROP FUNCTION worker_command_projection_gate()');
    echo "Disposable projection gate removed.\n";
    exit(0);
}
$projectionModes = [
    'verify-projection-blocked',
    'verify-projection-contained',
    'kill-relay-projecting',
];

if (in_array($mode, $projectionModes, true)) {
    $projectionClaim = $db->fetchAssociative(<<<'SQL'
        SELECT id, lease_token, lease_until FROM domain_event_outbox
        WHERE event_name = 'user.registered' AND payload->>'email' = :email
            AND lease_token IS NOT NULL AND lease_until > clock_timestamp()
            AND relayed_at IS NULL AND attempts = 0 AND next_attempt_at IS NULL AND dead_lettered_at IS NULL
        SQL, ['email' => 'worker-command@baander.app']);
    if (
        $projectionClaim === false
        || (int) $db->fetchOne('SELECT count(*) FROM notifications') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_receipt') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_delivery') !== 0
    ) {
        throw new RuntimeException(
            'Projection claim must remain committed with zero visible receipt, projection, delivery or failure effects.',
        );
    }
    $projecting = (int) $db->fetchOne(<<<'SQL'
        SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
        WHERE l.locktype = 'advisory' AND l.classid = 0 AND l.objid = 87365022
            AND NOT l.granted AND a.xact_start IS NOT NULL
            AND a.query ILIKE '%INSERT INTO notifications%'
        SQL);
    if ($mode === 'verify-projection-contained') {
        if (
            $projecting !== 0
            || ($arguments[4] ?? null) !== $projectionClaim['lease_token']
            || ($arguments[5] ?? null) !== $projectionClaim['lease_until']
        ) {
            throw new RuntimeException(
                'Contained projection relay must roll back its transaction and preserve the unchanged original claim.',
            );
        }
        echo "Killed projection transaction rolled back; unchanged lease and zero durable effects remain.\n";
        exit(0);
    }
    if ($projecting !== 1) {
        throw new RuntimeException('Relay has not reached notification flush inside its receipt/projection transaction.');
    }
    if ($mode === 'verify-projection-blocked') {
        echo json_encode($projectionClaim, JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
}

$claimedEvent = null;
if (in_array($mode, ['verify-claim-blocked', 'verify-claim-contained', 'kill-relay-claimed'], true)) {
    $claimedEvent = $db->fetchAssociative(<<<'SQL'
        SELECT id, lease_token, lease_until FROM domain_event_outbox
        WHERE event_name = 'user.registered' AND payload->>'email' = :email
            AND lease_token IS NOT NULL AND lease_until > clock_timestamp()
            AND relayed_at IS NULL AND attempts = 0 AND next_attempt_at IS NULL AND dead_lettered_at IS NULL
        SQL, ['email' => 'worker-command@baander.app']);
    if ($claimedEvent === false || (int) $db->fetchOne('SELECT count(*) FROM notifications') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_receipt') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_delivery') !== 0) {
        throw new RuntimeException('Claim must be committed and unexpired with zero projection, receipt, delivery or failure effects.');
    }
    $blocked = (int) $db->fetchOne(<<<'SQL'
        SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
        WHERE l.locktype = 'advisory' AND l.classid = 0 AND l.objid = 87365021
            AND NOT l.granted AND a.query LIKE 'UPDATE domain_event_outbox SET lease_until%'
        SQL);
    if ($mode === 'verify-claim-contained') {
        if ($blocked !== 0 || ($arguments[4] ?? null) !== $claimedEvent['lease_token']
            || ($arguments[5] ?? null) !== $claimedEvent['lease_until']) {
            throw new RuntimeException('Contained relay must leave the same committed claim with no blocked backend: ' . json_encode(['blocked' => $blocked, 'sameToken' => ($arguments[4] ?? null) === $claimedEvent['lease_token'], 'sameExpiry' => ($arguments[5] ?? null) === $claimedEvent['lease_until']], JSON_THROW_ON_ERROR));
        }
        echo "Contained relay left its original unexpired claim and zero effects.\n";
        exit(0);
    }
    if ($blocked !== 1) {
        throw new RuntimeException('Relay has not reached the committed-claim renewal boundary.');
    }
    if ($mode === 'verify-claim-blocked') {
        echo json_encode($claimedEvent, JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
}
if ($mode === 'verify-claim-recovered') {
    $originalExpiry = $arguments[4] ?? null;
    if (!is_string($originalExpiry) || $originalExpiry === ''
        || (int) $db->fetchOne(<<<'SQL'
            SELECT count(*) FROM domain_event_outbox_receipt r
            JOIN domain_event_outbox o ON o.id = r.outbox_id
            WHERE o.event_name = 'user.registered' AND o.payload->>'email' = :email
                AND o.relayed_at IS NOT NULL AND o.lease_token IS NULL AND o.lease_until IS NULL
                AND r.consumer = 'notifications.v1' AND r.processed_at >= CAST(:originalExpiry AS timestamptz)
            SQL, ['email' => 'worker-command@baander.app', 'originalExpiry' => $originalExpiry]) !== 1) {
        throw new RuntimeException('The single projection receipt must be committed after the original claim naturally expires.');
    }
    echo "Projection receipt committed after the unchanged original claim expiry.\n";
    exit(0);
}
if ($mode === 'seed-scheduler') {
    $job = Uuid::v7();
    $request = Uuid::v7();
    $db->executeStatement(<<<'SQL'
        INSERT INTO scheduled_jobs (id, public_id, revision, name, expression, job_type, command, status, parameters, created_at, updated_at, run_count)
        VALUES (:id, :public_id, :revision, 'Worker command scheduler fixture', '* * * * *', 'console', 'app:transcode:cache-sweep', 'paused', '{"dry-run":true}', clock_timestamp(), clock_timestamp(), 0)
        SQL, ['id' => $job->toString(), 'public_id' => new PublicId()->toString(), 'revision' => Uuid::v7()->toString()]);
    if (new DoctrineSchedulerManualOccurrenceRecorder($db)->record($job, $request) === null
        || (int) $db->fetchOne('SELECT count(*) FROM scheduler_occurrences WHERE dispatched_at IS NOT NULL') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM scheduler_occurrence_executions') !== 0) {
        throw new RuntimeException('Manual request must remain durable and undispatched before lease admission.');
    }
    echo "Real manual occurrence captured before worker lease admission.\n";
    exit(0);
}
if ($mode === 'verify-scheduler' || $mode === 'replay-scheduler') {
    $occurrence = $db->fetchAssociative(<<<'SQL'
        SELECT o.id, o.dispatched_at, e.returned_at, e.deployment_namespace, e.deployment_boot_id, e.deployment_epoch
        FROM scheduler_occurrences o JOIN scheduler_occurrence_executions e ON e.occurrence_id = o.id
        WHERE o.origin = 'manual' AND o.command = 'app:transcode:cache-sweep'
        SQL);
    if ($occurrence === false || $occurrence['dispatched_at'] === null || $occurrence['returned_at'] === null
        || $occurrence['deployment_namespace'] !== $namespace || $occurrence['deployment_boot_id'] !== $bootId
        || (int) $occurrence['deployment_epoch'] !== 1
        || (int) $db->fetchOne('SELECT count(*) FROM scheduler_occurrence_executions') !== 1
        || (int) $db->fetchOne('SELECT run_count FROM scheduled_jobs WHERE command = :command', ['command' => 'app:transcode:cache-sweep']) !== 1
        || $db->fetchOne("SELECT 1 FROM scheduled_jobs WHERE command = 'app:transcode:cache-sweep' AND last_error IS NULL AND last_result LIKE '%DRY RUN%'") === false) {
        $job = $db->fetchAssociative("SELECT run_count, last_error IS NULL AS no_error, last_result LIKE '%DRY RUN%' AS dry_run FROM scheduled_jobs WHERE command = 'app:transcode:cache-sweep'");
        throw new RuntimeException('Real scheduler/consumer must finish the manual console occurrence exactly once under its admitted lease: ' . json_encode(['receipt' => $occurrence, 'job' => $job], JSON_THROW_ON_ERROR));
    }
    $redis = new Redis();
    $redis->connect('redis', 6379, 1.0);
    $redis->auth(['default', '6706af0164f758b3cf2c9fe7d5446dbb']);
    $pending = $redis->xPending('scheduler_occurrences', 'baander');
    if (!is_array($pending) || ($pending[0] ?? null) !== 0 || $redis->xLen('scheduler_occurrences') !== 0
        || $redis->zCard('scheduler_occurrences__queue') !== 0 || (int) $db->fetchOne('SELECT count(*) FROM failed_messages') !== 0) {
        throw new RuntimeException('Scheduler occurrence must be acknowledged without retries or dead letters.');
    }
    if ($mode === 'replay-scheduler') {
        // A returned occurrence is never claimed again by the relay. Exercise the
        // consumer's retained deduplication guard with an actual duplicate delivery.
        $transport = new RedisTransport(
            Connection::fromDsn('redis://default:6706af0164f758b3cf2c9fe7d5446dbb@redis:6379/scheduler_occurrences/baander'),
            MessageCodecFactory::signingSerializer(),
        );
        $transport->send(new Envelope(new ExecuteScheduledOccurrenceCommand(Uuid::fromString($occurrence['id']))));
        echo "Replayed duplicate scheduler envelope after confirmed execution.\n";
    } else {
        echo "Independent observer verified one scheduler execution and clean dedicated-stream acknowledgment.\n";
    }
    exit(0);
}
if ($mode === 'seed-outbox') {
    new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');
    $kernel = new Kernel('prod', false);
    $kernel->boot();
    $em = $kernel->getContainer()->get('doctrine')->getManager();
    $user = new UserEntity(new PublicId(), 'Worker Command User', 'worker-command@baander.app', 'unused-password');
    $em->persist($user); // Unverified: CreateNotificationHandler does not enqueue email.
    foreach (['email', 'push', 'webhook'] as $channel) {
        $preference = new NotificationPreferenceEntity(Uuid::v7());
        $preference->setUserId($user->getId());
        $preference->setCategory('security');
        $preference->setChannel($channel);
        $preference->setEnabled(false);
        $em->persist($preference);
    }
    $em->flush();
    $kernel->getContainer()->get('event_dispatcher')->dispatch(new UserRegistered($user->getId(), $user->getPublicId(), Email::fromString($user->getEmail()), $user->getName()));
    if ((int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox') !== 1 || (int) $db->fetchOne('SELECT count(*) FROM notifications') !== 0 || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_delivery') !== 0 || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_receipt') !== 0) {
        throw new RuntimeException('Real capture must commit exactly one pending event without projecting it.');
    }
    $kernel->shutdown();
    echo "Real UserRegistered event captured; outbound preferences disabled.\n";
    exit(0);
}
if ($mode === 'verify-outbox' || $mode === 'replay-outbox') {
    $event = $db->fetchAssociative("SELECT id, relayed_at, attempts, dead_lettered_at FROM domain_event_outbox WHERE event_name = 'user.registered' AND payload->>'email' = :email", ['email' => 'worker-command@baander.app']);
    if ($event === false || $event['relayed_at'] === null || (int) $event['attempts'] !== 0 || $event['dead_lettered_at'] !== null
        || (int) $db->fetchOne("SELECT count(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.email = :email AND n.event_type = 'user.registered'", ['email' => 'worker-command@baander.app']) !== 1
        || (int) $db->fetchOne("SELECT count(*) FROM domain_event_outbox_receipt WHERE outbox_id = :id AND consumer = 'notifications.v1'", ['id' => $event['id']]) !== 1
        || (int) $db->fetchOne('SELECT count(*) FROM domain_event_outbox_delivery') !== 2
        || (int) $db->fetchOne("SELECT count(*) FROM domain_event_outbox_delivery d JOIN notifications n ON n.public_id = d.notification_id JOIN users u ON u.id = n.user_id WHERE u.email = :email AND d.channel IN ('push', 'webhook') AND d.relayed_at IS NOT NULL AND d.attempts = 0 AND d.dead_lettered_at IS NULL", ['email' => 'worker-command@baander.app']) !== 2) {
        throw new RuntimeException('Real command has not committed the expected projection, receipt and two durable Redis handoffs.');
    }
    $redis = new Redis();
    $redis->connect('redis', 6379, 1.0);
    $redis->auth(['default', '6706af0164f758b3cf2c9fe7d5446dbb']);
    $pending = $redis->xPending('messages', 'baander');
    if (!is_array($pending) || ($pending[0] ?? null) !== 0 || $redis->xLen('messages') !== 0
        || (int) $db->fetchOne('SELECT count(*) FROM failed_messages') !== 0 || $redis->zCard('messages__queue') !== 0) {
        throw new RuntimeException('Confirmed handoffs have not both been consumed and acknowledged without retries/dead letters.');
    }
    if ($mode === 'replay-outbox') {
        $db->executeStatement('UPDATE domain_event_outbox SET relayed_at = NULL WHERE id = :id', ['id' => $event['id']]);
        echo "Simulated lost event acknowledgment after committed effects.\n";
    } else {
        echo "Independent observer verified one projection/receipt, two handoffs and clean async acknowledgments.\n";
    }
    exit(0);
}
$row = $db->fetchAssociative('SELECT owner_boot_id, state, epoch FROM worker_deployment_leases WHERE namespace = :namespace', ['namespace' => $namespace]);
$expectedEpoch = $mode === 'ready-recovered' ? 2 : 1;
if ($row === false || $row['owner_boot_id'] !== $bootId || $row['state'] !== 'active' || (int) $row['epoch'] !== $expectedEpoch) {
    throw new RuntimeException('Expected the active deployment reservation at epoch ' . $expectedEpoch . '.');
}
if ($mode === 'expire') {
    $changed = $db->executeStatement("UPDATE worker_deployment_leases SET expires_at = clock_timestamp() - INTERVAL '1 second' WHERE namespace = :namespace AND owner_boot_id = :boot AND state = 'active' AND epoch = 1", ['namespace' => $namespace, 'boot' => $bootId]);
    if ($changed !== 1) {
        throw new RuntimeException('Could not expire the exact disposable deployment reservation.');
    }
    echo "Expired the exact original reservation; ownership remains active.\n";
    exit(0);
}
if ($mode === 'retire') {
    if (!new DoctrineDeploymentRetirement($db)->requestRetirement($namespace, $bootId)) {
        throw new RuntimeException('Could not request retirement of the exact disposable deployment boot.');
    }
    echo "Requested retirement of the exact boot; the operator's stop signal is never sent.\n";
    exit(0);
}
if ($mode === 'lease-ready') {
    exit(0);
}
if ($mode === 'reserved') {
    echo "Original deployment lease remains reserved.\n";
    exit(0);
}

// Worker programs are found by argument vector and their roles read from BAANDER_WORKER_ROLES;
// the readiness role model decides which worker IDs the unit's layout runs and with which roles.
$unit = getenv('BAANDER_WORKER_UNIT');
if (!in_array($unit, ['control', 'execution'], true)) {
    throw new RuntimeException('Fixture requires an explicit deployment unit.');
}
$home = dirname(__DIR__, 3);
$deploymentProfile = DeploymentProfile::fromEnvironment();
$claims = [];
$pids = [];
$profile = null;
foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
    $pid = (int) (dirname($path) |> basename(...));
    $command = @file_get_contents($path);
    if ($pid === 1 || $pid === getmypid() || $command === false) {
        continue;
    }
    $arguments = explode("\0", rtrim($command, "\0"));
    $programRoles = WorkerReadinessObservation::programRoles($arguments, $home);
    if ($programRoles === null) {
        continue;
    }
    $status = @file_get_contents(dirname($path) . '/status');
    if ($status === false || preg_match('/^PPid:\s+(\d+)$/m', $status, $matches) !== 1 || (int) $matches[1] !== 1) {
        throw new RuntimeException('Production role is not a direct child of PID 1.');
    }
    $environment = @file_get_contents(dirname($path) . '/environ');
    if ($environment === false) {
        throw new RuntimeException('Could not inspect production role launch identity.');
    }
    if (preg_match('/(?:^|\x00)BAANDER_WORKER_AUTOSCALING_PROFILE=([^\x00]+)(?:\x00|$)/', $environment, $profileMatch) !== 1) {
        throw new RuntimeException('Production role has no inherited autoscaling profile.');
    }
    $roleProfile = WorkerAutoscalingProfile::fromJson($profileMatch[1]);
    if ($profile !== null && $profile->toJson() !== $roleProfile->toJson()) {
        throw new RuntimeException('Production roles disagree on the admitted autoscaling profile.');
    }
    $profile = $roleProfile;
    $identity = [];
    $fields = ['BAANDER_WORKER_NAMESPACE', 'BAANDER_WORKER_BOOT_ID', 'BAANDER_WORKER_LEASE_EPOCH', 'BAANDER_WORKER_ID', 'BAANDER_WORKER_ROLES',
        'BAANDER_WORKER_GENERATION', 'BAANDER_WORKER_UNIT', 'MESSENGER_CONSUMER_NAME'];
    foreach (explode("\0", $environment) as $entry) {
        $pair = explode('=', $entry, 2);
        if (count($pair) === 2 && in_array($pair[0], $fields, true)) {
            if (array_key_exists($pair[0], $identity)) {
                throw new RuntimeException('Duplicate production role launch identity field.');
            }
            $identity[$pair[0]] = $pair[1];
        }
    }
    $id = $identity['BAANDER_WORKER_ID'] ?? '';
    $roles = explode(',', $identity['BAANDER_WORKER_ROLES'] ?? '');
    if (count(array_unique($roles)) !== count($roles) || count($roles) !== count($programRoles) || array_diff($programRoles, $roles) !== []) {
        throw new RuntimeException('Production role launch names roles its program does not run: ' . implode(',', $programRoles));
    }
    if (isset($pids[$id])) {
        throw new RuntimeException('Duplicate production worker.');
    }
    $expectedIdentity = [
        'BAANDER_WORKER_NAMESPACE' => $namespace,
        'BAANDER_WORKER_BOOT_ID' => $bootId,
        'BAANDER_WORKER_LEASE_EPOCH' => (string) $row['epoch'],
        'BAANDER_WORKER_GENERATION' => '1',
        'BAANDER_WORKER_UNIT' => $unit,
    ];
    if ($roles !== ['native']) {
        $expectedIdentity['MESSENGER_CONSUMER_NAME'] = 'worker-' . substr(hash('xxh128', $namespace), 0, 16) . '-' . $bootId . '-' . $id . '-1';
    }
    foreach ($expectedIdentity as $name => $expectedValue) {
        if (($identity[$name] ?? null) !== $expectedValue) {
            throw new RuntimeException('Production role has incorrect launch identity field: ' . $name);
        }
    }
    $claims[$id] = $roles;
    $pids[$id] = $pid;
}
$profile ??= throw new RuntimeException('No resident autoscaling profile.');
$layout = WorkerReadinessObservation::layout($unit, $profile, $deploymentProfile);
WorkerReadinessObservation::verifyLayout($layout, $claims);
// Each role other than the per-slot consumer role also names the process that carries it, so the
// crash modes reach the outbox relay, scheduler and scheduled consumer in either layout.
foreach ($claims as $id => $roles) {
    foreach (array_diff($roles, ['consumer']) as $role) {
        $pids[$role] = $pids[$id];
    }
}
$carriers = static fn (string $role): array => array_keys(array_filter($layout, static fn (array $roles): bool => in_array($role, $roles, true)));
$redis = new Redis();
$redis->connect('redis', 6379, 1.0);
$redis->auth(['default', '6706af0164f758b3cf2c9fe7d5446dbb']);
$consumerReadiness = [];
foreach (['messages' => $carriers('consumer'), 'scheduler_occurrences' => $carriers('scheduled-consumer')] as $stream => $consumerIds) {
    $expected = array_map(static fn (string $id): string => 'worker-' . substr(hash('xxh128', $namespace), 0, 16) . '-' . $bootId . '-' . $id . '-1', $consumerIds);
    // Redis knows a consumer from its first read on, which on a slow machine comes after the role reports ready.
    $deadline = hrtime(true) + ($mode === 'readiness-observation' ? 0 : 10_000_000_000);
    while (true) {
        $consumerReadiness[$stream] = workerConsumerReadiness($expected, $redis->xInfo('CONSUMERS', $stream, 'baander'));
        if ($consumerReadiness[$stream]['missing'] === [] || hrtime(true) >= $deadline) {
            break;
        }
        usleep(100_000);
    }
    if ($mode !== 'readiness-observation' && $consumerReadiness[$stream]['missing'] !== []) {
        throw new RuntimeException('Admitted Redis consumer registration incomplete: ' . json_encode([$stream => $consumerReadiness[$stream]], JSON_THROW_ON_ERROR));
    }
}
if ($mode === 'readiness-observation') {
    try {
        $observed = WorkerReadinessObservation::observe($namespace, $bootId, $expectedEpoch, $unit, $profile->toJson(), $home, $deploymentProfile->toJson());
        $observation = ['success' => true, 'roles' => $observed];
    } catch (Throwable $error) {
        $safeMessages = [
            'Worker dependency endpoint unavailable.', 'Worker dependency unavailable.', 'Admitted worker consumer is unavailable.',
            'Worker role is not a live direct child of PID 1.', 'Duplicate worker launch identity.',
            'Worker consumer names unexpected transports.', 'Worker launch roles differ from its program.',
            'Duplicate or unidentified worker generation.', 'Worker launch identity differs from admission.',
            'Unknown worker unit.',
        ];
        // Role-set verdicts name only role names and the layout's worker IDs.
        $roleSetVerdict = '/\A(?:Worker roles claimed twice: |Unexpected worker process for roles |Worker process pair is incomplete; missing |Worker [a-z0-9-]+ runs )[a-z0-9 ,;-]+\.\z/D';
        $message = $error->getMessage();
        $observation = ['success' => false, 'class' => $error::class,
            'reason' => in_array($message, $safeMessages, true) || preg_match($roleSetVerdict, $message) === 1 ? $message : 'Private observer error omitted.'];
    }
    echo json_encode(['unit' => $unit, 'consumerRegistration' => $consumerReadiness, 'productionObservation' => $observation], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}
if (in_array($mode, ['kill-relay-claimed', 'kill-relay-projecting', 'kill-relay-after-send'], true)
    && !posix_kill($pids['relay'], SIGKILL)) {
    throw new RuntimeException('Could not kill the direct outbox relay child at its verified crash boundary.');
}
if (in_array($mode, ['kill-consumer', 'kill-consumer-before-ack'], true)
    && !posix_kill($pids[$mode === 'kill-consumer-before-ack' ? 'scheduled-consumer' : 'consumer-0'], SIGKILL)) {
    throw new RuntimeException('Could not kill the disposable consumer fixture.');
}
if ($mode === 'kill-scheduler' && !posix_kill($pids['scheduler'], SIGKILL)) {
    throw new RuntimeException('Could not kill the disposable scheduler fixture.');
}
echo json_encode(['namespace' => $namespace, 'bootId' => $bootId, ...$pids], JSON_THROW_ON_ERROR) . "\n";
