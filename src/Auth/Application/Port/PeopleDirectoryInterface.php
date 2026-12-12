<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\DirectoryPerson;
use App\Shared\Domain\Model\Uuid;

/**
 * Finds people by display name, for a user who looks for someone to invite. It answers names
 * and public IDs only, never an email address.
 */
interface PeopleDirectoryInterface
{
    /**
     * Enabled accounts, guests included, that have not expired and whose display name contains
     * the fragment, ignoring case: the users in `$rankFirst` first in that order, then the rest
     * by name.
     *
     * @param list<Uuid> $rankFirst
     *
     * @return list<DirectoryPerson> at most `$limit` people
     */
    public function findByName(string $fragment, int $limit, array $rankFirst = [], ?Uuid $excluding = null): array;
}
