<?php

declare(strict_types=1);

namespace App\Books\Infrastructure;

use App\Books\Application\Port\BookDownloadPermissionInterface;
use App\Download\Application\Port\DownloadPermissionInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(BookDownloadPermissionInterface::class)]
final readonly class BookDownloadPermission implements BookDownloadPermissionInterface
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
