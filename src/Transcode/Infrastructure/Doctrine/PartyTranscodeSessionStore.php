<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\PartyTranscodePlayback;
use App\Transcode\Application\Port\PartyTranscodeSessionPort;
use Doctrine\DBAL\Connection;

/** SQL because DQL has no advisory locks and the party columns are not part of the transcode aggregates. */
final readonly class PartyTranscodeSessionStore implements PartyTranscodeSessionPort
{
    private const int PARTY_STARTS_LOCK_SEED = 20261213010000;

    public function __construct(private Connection $connection)
    {
    }

    public function lockParty(Uuid $partyId): void
    {
        if (!$this->connection->isTransactionActive()) {
            // Outside a transaction the lock would end with its own statement and serialize nothing.
            throw new \LogicException('Lock the party\'s transcode starts inside the start\'s transaction.');
        }
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:party, ' . self::PARTY_STARTS_LOCK_SEED . '))',
            ['party' => $partyId->toString()],
        )->free();
        // The party columns' foreign keys take FOR KEY SHARE on the party's row when the start records
        // them. Taken here, before any transcode row lock, a start waits for a party turn's FOR UPDATE
        // while it holds no row that turn's item deletion clears, and later turns wait for the start.
        $this->connection->executeQuery(
            'SELECT 1 FROM party_sessions WHERE id = :party FOR KEY SHARE',
            ['party' => $partyId->toString()],
        )->free();
    }

    public function record(Uuid $sessionId, Uuid $jobId, PartyPlaybackGrant $grant): void
    {
        $tag = ['party' => $grant->partyId->toString(), 'item' => $grant->itemId->toString()];
        $this->connection->executeStatement(
            'UPDATE transcode_sessions SET party_id = :party, party_item_id = :item WHERE id = :session',
            $tag + ['session' => $sessionId->toString()],
        );
        // A job keeps the party of its last start: one request's later starts reuse its job.
        $this->connection->executeStatement(
            'UPDATE transcode_jobs SET party_id = :party, party_item_id = :item WHERE id = :job',
            $tag + ['job' => $jobId->toString()],
        );
    }

    public function playbacks(Uuid $partyId): array
    {
        return array_map(
            static fn (array $row): PartyTranscodePlayback => new PartyTranscodePlayback(
                Uuid::fromString((string) $row['id']),
                Uuid::fromString((string) $row['user_id']),
                (string) $row['request_id'],
                $row['party_item_id'] === null ? null : Uuid::fromString((string) $row['party_item_id']),
            ),
            $this->connection->fetchAllAssociative(
                'SELECT s.id, s.user_id, j.request_id, s.party_item_id FROM transcode_sessions s'
                . ' JOIN transcode_jobs j ON j.id = s.job_id'
                . ' WHERE s.party_id = :party AND ' . TranscodeSessionShareStore::HOLDING
                . ' ORDER BY s.id',
                ['party' => $partyId->toString()],
            ),
        );
    }

    public function partiesOf(Uuid $userId): array
    {
        return array_map(
            static fn (mixed $party): Uuid => Uuid::fromString((string) $party),
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT s.party_id FROM transcode_sessions s'
                . ' WHERE s.user_id = :user AND s.party_id IS NOT NULL AND ' . TranscodeSessionShareStore::HOLDING
                . ' ORDER BY s.party_id',
                ['user' => $userId->toString()],
            ),
        );
    }

    public function jobParty(Uuid $jobId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT party_id, party_item_id FROM transcode_jobs WHERE id = :job AND party_id IS NOT NULL AND party_item_id IS NOT NULL',
            ['job' => $jobId->toString()],
        );

        return $row === false ? null : [Uuid::fromString((string) $row['party_id']), Uuid::fromString((string) $row['party_item_id'])];
    }
}
