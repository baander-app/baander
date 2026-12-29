<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Application\Port\IssuePageTextInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(IssuePageTextInterface::class)]
final readonly class IssuePageTextQuery implements IssuePageTextInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function of(Uuid $copy, int $page): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT text FROM issue_page_texts WHERE copy_id = :copy AND page = :page',
            ['copy' => $copy->toString(), 'page' => $page],
        );
    }
}
