<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\MovieActivityWritePortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MovieActivityWrite implements MovieActivityWritePortInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private TransactionPortInterface $transaction,
    ) {
    }

    public function run(Uuid $member, Uuid $movie, callable $operation): mixed
    {
        return $this->transaction->run(function () use ($member, $movie, $operation): mixed {
            // A transaction advisory lock also serializes first writes before any activity row exists.
            $this->manager->getConnection()->executeQuery(
                'SELECT pg_advisory_xact_lock(hashtextextended(:identity, 0))',
                ['identity' => 'movie-activity:' . $member->toString() . ':' . $movie->toString()],
            )->free();
            return $operation();
        });
    }
}
