<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Domain\ValueObject\AacImplementation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class AudioRenditionRuntime implements AudioRenditionRuntimePort
{
    use MediaRuntimeOwnership;

    /** A member may have this many unfinished conversions of books and episodes. */
    private const int CONVERSIONS_PER_MEMBER = 2;

    private const string ROW = <<<'SQL'
        audio_rendition_runtime.*, (claim_token IS NOT NULL AND lease_expires_at > clock_timestamp()) AS ownership_live,
        (state = 'failed' AND updated_at > clock_timestamp() - interval '1 minute') AS failed_lately
        SQL;

    /** Unfinished work that no worker holds: it is queued, or its worker died. */
    private const string CLAIMABLE = "state IN ('pending', 'running') AND (claim_token IS NULL OR lease_expires_at <= clock_timestamp())";

    /** A waiting request marks its row each second, and a client that was told to come back does so within seconds. */
    private const string WAITED_FOR = "requested_at > statement_timestamp() - interval '30 seconds'";

    private const string REOPENED = "state = 'pending', partial_path = NULL, final_path = NULL, error = NULL, failed_aac_implementation = NULL, failure_retryable = false";

    /** Whose conversion it was is forgotten with its end. */
    private const string FINISHED = 'requester_user_id = NULL';

    public function __construct(private readonly Connection $connection) {}

    public function admit(AudioRenditionInput $input): AudioRenditionRuntimeSnapshot
    {
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO audio_rendition_runtime (rendition_key, track_key, source_signature, source_path, format, bitrate, mode, stream_index, output_container, source_hash, output_directory, length_ms, state, generation, updated_at, requested_at)
VALUES (:key, :track, :signature, :path, :format, :bitrate, :mode, :stream, :container, :hash, :directory, :length, 'pending', 0, clock_timestamp(), clock_timestamp()) ON CONFLICT DO NOTHING
SQL, self::columns($input));
        $runtime = $this->find($input->key()) ?? throw new \LogicException('Audio rendition admission disappeared.');
        if ($runtime->input->sourcePath !== $input->sourcePath || $runtime->input->outputDirectory !== $input->outputDirectory) {
            throw new \LogicException('An admitted audio rendition has an immutable input and output root.');
        }
        return $runtime;
    }

    public function enqueue(AudioRenditionInput $input, ?Uuid $member = null, ?int $ended = null): bool
    {
        $isJoined = $this->connection->executeStatement(
            "UPDATE audio_rendition_runtime SET requested_at = clock_timestamp() WHERE rendition_key = ? AND state IN ('pending', 'running')",
            [$input->key()],
        ) === 1;

        return $isJoined || $this->connection->transactional(function () use ($input, $member, $ended): bool {
            if ($member !== null && !$this->hasPlaceFor($member)) {
                return false;
            }
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO audio_rendition_runtime (
                        rendition_key, track_key, source_signature, source_path, format, bitrate, mode, stream_index, output_container,
                        source_hash, output_directory, length_ms, requester_user_id, state, generation, updated_at, requested_at)
                    VALUES (
                        :key, :track, :signature, :path, :format, :bitrate, :mode, :stream, :container,
                        :hash, :directory, :length, :member, 'pending', 0, clock_timestamp(), clock_timestamp())
                    ON CONFLICT (rendition_key) DO UPDATE SET
                        output_directory = EXCLUDED.output_directory, length_ms = EXCLUDED.length_ms, requester_user_id = EXCLUDED.requester_user_id,
                        requested_at = EXCLUDED.requested_at, updated_at = EXCLUDED.updated_at,
                    SQL . ' ' . self::REOPENED . ', ' . $this->clearOwnerSql()
                    . " WHERE audio_rendition_runtime.state IN ('complete', 'failed') AND audio_rendition_runtime.generation = :ended",
                self::columns($input) + ['member' => $member?->toString(), 'ended' => $ended],
            );

            return true;
        });
    }

    public function find(string $key): ?AudioRenditionRuntimeSnapshot
    {
        $row = $this->connection->fetchAssociative('SELECT ' . self::ROW . ' FROM audio_rendition_runtime WHERE rendition_key = ?', [$key]);
        return $row === false ? null : $this->snapshot($row);
    }

    public function watch(string $key): ?AudioRenditionRuntimeSnapshot
    {
        $row = $this->connection->fetchAssociative(
            "UPDATE audio_rendition_runtime SET requested_at = clock_timestamp() WHERE rendition_key = ? AND state IN ('pending', 'running') RETURNING " . self::ROW,
            [$key],
        );

        return $row === false ? $this->find($key) : $this->snapshot($row);
    }

    /** A row that another transaction holds is passed over, so this waits for nobody while it holds others. */
    public function removeAbandoned(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM audio_rendition_runtime WHERE rendition_key IN (SELECT rendition_key FROM audio_rendition_runtime WHERE '
            . self::CLAIMABLE . " AND requested_at < clock_timestamp() - interval '1 hour' FOR UPDATE SKIP LOCKED)",
        );
    }

    /** @return list<AudioRenditionRuntimeSnapshot> */
    public function pending(int $limit = 100): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::ROW . ' FROM audio_rendition_runtime WHERE ' . self::CLAIMABLE
            . ' ORDER BY ' . self::WAITED_FOR . ' DESC, CASE WHEN ' . self::WAITED_FOR . ' THEN updated_at END, requested_at DESC, rendition_key LIMIT ?',
            [max(1, min(1000, $limit))],
            [ParameterType::INTEGER],
        );
        return array_map($this->snapshot(...), $rows);
    }

    public function claim(string $key, MediaWorkerIdentity $worker, int $leaseSeconds = 15): ?AudioRenditionClaim
    {
        $this->validateSeconds($leaseSeconds);
        return $this->connection->transactional(function () use ($key, $worker, $leaseSeconds): ?AudioRenditionClaim {
            $row = $this->locked('audio_rendition_runtime', 'rendition_key', $key);
            if ($row === null || !in_array($row['state'], ['pending', 'running'], true) || $this->live($row)) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $this->connection->executeStatement('UPDATE audio_rendition_runtime SET worker_namespace = :worker_namespace, worker_boot_id = :worker_boot_id, worker_id = :worker_id, worker_launch_generation = :worker_launch_generation, worker_lease_epoch = :worker_lease_epoch, claim_token = :claim_token, lease_expires_at = clock_timestamp() + :ttl * interval \'1 second\', generation = generation + 1, state = \'pending\', partial_path = NULL, final_path = NULL, error = NULL, failed_aac_implementation = NULL, failure_retryable = false, updated_at = clock_timestamp() WHERE rendition_key = :key', $this->owner($worker, $token) + ['ttl' => $leaseSeconds, 'key' => $key]);
            return new AudioRenditionClaim($this->find($key) ?? throw new \LogicException('Claimed rendition disappeared.'), $worker, $token);
        });
    }

    public function renew(AudioRenditionClaim $claim, int $leaseSeconds = 15): bool
    {
        $this->validateSeconds($leaseSeconds);
        return $this->mutate($claim, "lease_expires_at = clock_timestamp() + :ttl * interval '1 second'", ['ttl' => $leaseSeconds]);
    }

    public function start(AudioRenditionClaim $claim, string $partialPath, string $finalPath): bool
    {
        $directory = $claim->runtime->generationDirectory();
        foreach ([$partialPath, $finalPath] as $path) {
            if (dirname($path) !== $directory || basename($path) === '.' || basename($path) === '..') {
                throw new \InvalidArgumentException('Audio publication paths must be direct children of the claimed generation directory.');
            }
        }
        return $this->mutate($claim, "state = 'running', partial_path = :partial, final_path = :final", ['partial' => $partialPath, 'final' => $finalPath]);
    }

    public function withOwnership(AudioRenditionClaim $claim, callable $operation): bool
    {
        $lost = new \RuntimeException('Audio rendition ownership changed during publication.');
        try {
            return $this->connection->transactional(function () use ($claim, $operation, $lost): bool {
                $row = $this->locked('audio_rendition_runtime', 'rendition_key', $claim->runtime->key);
                if (!$this->ownsClaim($row, $claim) || !in_array($row['state'], ['pending', 'running'], true)) {
                    return false;
                }
                $operation();
                $published = $this->locked('audio_rendition_runtime', 'rendition_key', $claim->runtime->key);
                if (!$this->ownsClaim($published, $claim)) {
                    throw $lost;
                }
                return true;
            });
        } catch (\Throwable $error) {
            if ($error === $lost) {
                return false;
            }
            throw $error;
        }
    }

    public function complete(AudioRenditionClaim $claim): bool
    {
        return $this->mutate($claim, "state = 'complete', " . self::FINISHED, [], true);
    }

    public function resetCompleted(string $key, int $generation): bool
    {
        return $this->reopen($key, $generation, static fn (array $row): bool => $row['state'] === 'complete');
    }

    public function fail(AudioRenditionClaim $claim, string $error, ?AacImplementation $aacImplementation = null): bool
    {
        return $this->mutate($claim, "state = 'failed', error = :error, failed_aac_implementation = :aac, " . self::FINISHED, ['error' => $error, 'aac' => $aacImplementation?->value]);
    }

    public function resetFailed(string $key, int $generation, AacImplementation $current): bool
    {
        return $this->reopen($key, $generation, static fn (array $row): bool => $row['state'] === 'failed'
            && $row['failed_aac_implementation'] !== null
            && $row['failed_aac_implementation'] !== $current->value);
    }

    public function refuse(AudioRenditionClaim $claim, string $error): bool
    {
        return $this->mutate($claim, "state = 'failed', error = :error, failed_aac_implementation = NULL, failure_retryable = true, " . self::FINISHED, ['error' => $error]);
    }

    public function resetRefused(string $key, int $generation): bool
    {
        return $this->reopen($key, $generation, static fn (array $row): bool => $row['state'] === 'failed' && $row['failure_retryable'] === true);
    }

    public function defer(AudioRenditionClaim $claim): bool
    {
        return $this->mutate($claim, "state = 'pending', partial_path = NULL, final_path = NULL, " . $this->clearOwnerSql());
    }

    /**
     * The lock on the account makes the member's requests take turns, so that no two of them take the last place, and
     * comes before those on the conversions, as in the deletion of an account.
     */
    private function hasPlaceFor(Uuid $member): bool
    {
        $parameters = ['member' => $member->toString()];
        $this->connection->executeQuery('SELECT 1 FROM users WHERE id = :member FOR NO KEY UPDATE', $parameters)->free();
        $unfinished = $this->connection->fetchOne('SELECT count(*) FROM audio_rendition_runtime WHERE requester_user_id = :member', $parameters);

        return $unfinished < self::CONVERSIONS_PER_MEMBER || $this->connection->executeStatement(
            'DELETE FROM audio_rendition_runtime WHERE rendition_key = (SELECT rendition_key FROM audio_rendition_runtime WHERE requester_user_id = :member AND '
            . self::CLAIMABLE . ' AND NOT (' . self::WAITED_FOR . ') ORDER BY requested_at LIMIT 1 FOR UPDATE SKIP LOCKED)',
            $parameters,
        ) === 1;
    }

    /** @return array<string, int|string|null> */
    private static function columns(AudioRenditionInput $input): array
    {
        return [
            'key' => $input->key(),
            'track' => $input->trackKey,
            'signature' => $input->sourceSignature,
            'path' => $input->sourcePath,
            'format' => $input->format->value,
            'bitrate' => $input->bitrate,
            'mode' => $input->mode,
            'stream' => $input->streamIndex,
            'container' => $input->outputContainer,
            'hash' => $input->sourceHash,
            'directory' => $input->outputDirectory,
            'length' => $input->lengthMs,
        ];
    }

    /**
     * Return the locked row of the observed generation to pending without an owner.
     * @param \Closure(array<string, mixed>): bool $observed
     */
    private function reopen(string $key, int $generation, \Closure $observed): bool
    {
        return $this->connection->transactional(function () use ($key, $generation, $observed): bool {
            $row = $this->locked('audio_rendition_runtime', 'rendition_key', $key);
            if ($row === null || (int) $row['generation'] !== $generation || !$observed($row)) {
                return false;
            }
            return $this->connection->executeStatement('UPDATE audio_rendition_runtime SET ' . self::REOPENED . ', ' . $this->clearOwnerSql() . ', updated_at = clock_timestamp(), requested_at = clock_timestamp() WHERE rendition_key = ?', [$key]) === 1;
        });
    }

    /** @param array<string, mixed> $parameters */
    private function mutate(AudioRenditionClaim $claim, string $assignment, array $parameters = [], bool $requiresRunning = false): bool
    {
        return $this->connection->transactional(function () use ($claim, $assignment, $parameters, $requiresRunning): bool {
            $row = $this->locked('audio_rendition_runtime', 'rendition_key', $claim->runtime->key);
            if (!$this->ownsClaim($row, $claim)
                || !in_array($row['state'], ['pending', 'running'], true)
                || ($requiresRunning && ($row['state'] !== 'running' || $row['final_path'] === null))
            ) {
                return false;
            }
            return $this->connection->executeStatement('UPDATE audio_rendition_runtime SET ' . $assignment . ', updated_at = clock_timestamp() WHERE rendition_key = :key AND lease_expires_at > clock_timestamp()', $parameters + ['key' => $claim->runtime->key]) === 1;
        });
    }

    /** @param array<string, mixed>|null $row */
    private function ownsClaim(?array $row, AudioRenditionClaim $claim): bool
    {
        return $row !== null
            && (int) $row['generation'] === $claim->runtime->generation
            && $this->owns($row, $claim->worker, $claim->token);
    }

    /** @param array<string, mixed> $row */
    private function snapshot(array $row): AudioRenditionRuntimeSnapshot
    {
        return new AudioRenditionRuntimeSnapshot($row['rendition_key'], new AudioRenditionInput($row['track_key'], $row['source_signature'], $row['source_path'], AudioRenditionFormat::from($row['format']), $row['bitrate'] === null ? null : (int) $row['bitrate'], $row['output_directory'], mode: $row['mode'], streamIndex: $row['stream_index'] === null ? null : (int) $row['stream_index'], outputContainer: $row['output_container'], sourceHash: $row['source_hash'], lengthMs: $row['length_ms']), $row['state'], (int) $row['generation'], $row['partial_path'], $row['final_path'], $row['error'], array_key_exists('ownership_live', $row) ? (bool) $row['ownership_live'] : $this->live($row), $row['failed_aac_implementation'] === null ? null : AacImplementation::from($row['failed_aac_implementation']), (bool) $row['failure_retryable'], $row['failed_lately'] ?? false);
    }
}
