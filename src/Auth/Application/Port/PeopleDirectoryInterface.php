<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\DirectoryPerson;
use App\Shared\Domain\Model\Uuid;

/**
 * Looks people up by display name, for a user who looks for someone to invite, and by internal
 * identity, for administration lists. It answers names and public IDs only, never an email address.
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

    /**
     * The named accounts among these internal user IDs, including disabled and expired ones, keyed
     * by their internal ID as the directory's caller holds it.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, DirectoryPerson>
     */
    public function findByIds(array $ids): array;
}
