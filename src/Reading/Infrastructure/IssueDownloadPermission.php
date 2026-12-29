<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure;

use App\Download\Application\Port\DownloadPermissionInterface;
use App\Reading\Application\Port\IssueDownloadPermissionInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(IssueDownloadPermissionInterface::class)]
final readonly class IssueDownloadPermission implements IssueDownloadPermissionInterface
{
    public function __construct(private DownloadPermissionInterface $permission)
    {
    }

    #[\Override]
    public function allows(Uuid $member): bool
    {
        return $this->permission->allows($member);
    }
}
