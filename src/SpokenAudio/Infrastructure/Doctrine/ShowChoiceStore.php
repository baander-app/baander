<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Port\ShowChoiceStoreInterface;
use App\SpokenAudio\Application\Query\ShowChoice;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for lock modes other than FOR UPDATE and for the upsert. */
#[AsAlias(ShowChoiceStoreInterface::class)]
final readonly class ShowChoiceStore implements ShowChoiceStoreInterface
{
    public function __construct(private Connection $connection) {}

    /** FOR KEY SHARE, the mode of the foreign-key check: it lets an import describe the show, and stops one that removes it. */
    #[\Override]
    public function holdShow(PublicId $show, LibraryReadScope $scope): ?Uuid
    {
        $row = $this->transaction()->fetchAssociative('SELECT id, library_id FROM podcast_shows WHERE public_id = :id FOR KEY SHARE', ['id' => $show->toString()]);

        return $row === false || !$scope->allows(Uuid::fromString($row['library_id'])) ? null : Uuid::fromString($row['id']);
    }

    #[\Override]
    public function setOrder(Uuid $member, Uuid $show, bool $oldestFirst): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO podcast_show_choices (user_id, show_id, oldest_first)
                VALUES (:member, :show, :oldest)
                ON CONFLICT (user_id, show_id) DO UPDATE SET oldest_first = EXCLUDED.oldest_first
                SQL,
            ['member' => $member->toString(), 'show' => $show->toString(), 'oldest' => $oldestFirst],
            ['oldest' => Types::BOOLEAN],
        );
    }

    #[\Override]
    public function setSpeed(Uuid $member, Uuid $show, ?ListeningSpeed $speed): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO podcast_show_choices (user_id, show_id, oldest_first, speed)
                VALUES (:member, :show, FALSE, :speed)
                ON CONFLICT (user_id, show_id) DO UPDATE SET speed = EXCLUDED.speed
                SQL,
            ['member' => $member->toString(), 'show' => $show->toString(), 'speed' => $speed?->hundredths],
            ['speed' => Types::SMALLINT],
        );
    }

    #[\Override]
    public function setMessages(Uuid $member, Uuid $show, bool $notify): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO podcast_show_choices (user_id, show_id, oldest_first, notify)
                VALUES (:member, :show, FALSE, :notify)
                ON CONFLICT (user_id, show_id) DO UPDATE SET notify = EXCLUDED.notify
                SQL,
            ['member' => $member->toString(), 'show' => $show->toString(), 'notify' => $notify],
            ['notify' => Types::BOOLEAN],
        );
    }

    #[\Override]
    public function find(Uuid $member, Uuid $show): ShowChoice
    {
        $row = $this->connection->fetchAssociative(
            'SELECT oldest_first, speed, notify FROM podcast_show_choices WHERE user_id = :member AND show_id = :show',
            ['member' => $member->toString(), 'show' => $show->toString()],
        );

        return $row === false ? new ShowChoice() : new ShowChoice($row['oldest_first'], $row['speed'] === null ? null : new ListeningSpeed($row['speed']), $row['notify']);
    }

    private function transaction(): Connection
    {
        return $this->connection->isTransactionActive()
            ? $this->connection
            : throw new LogicException('Choices for a show are written inside the transaction that holds their member and show.');
    }
}
