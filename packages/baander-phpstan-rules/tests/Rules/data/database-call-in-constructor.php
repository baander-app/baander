<?php

declare(strict_types=1);

namespace App\Fixture;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final class AskingReader
{
    private Connection $connection;
    private string $database;

    public function __construct(EntityManagerInterface $manager, private ?ManagerRegistry $registry, Connection $other)
    {
        $this->connection = $manager->getConnection();
        $this->registry?->getManager();
        $this->database = (string) $other->getDatabase();
    }
}

final class WaitingReader
{
    private Closure $connect;
    private Closure $flush;

    public function __construct(private EntityManagerInterface $manager, \DateTimeImmutable $now)
    {
        $this->connect = static fn (): Connection => $manager->getConnection();
        $this->flush = $manager->flush(...);
        $now->format('c');
    }

    public function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
