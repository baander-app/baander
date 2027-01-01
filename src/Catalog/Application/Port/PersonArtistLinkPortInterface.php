<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface PersonArtistLinkPortInterface
{
    public function needsReconciliation(Uuid $artistId, string $mbid, ?string $type): bool;

    /**
     * In a transaction that holds no lock yet: it waits for other writers of the person, and only then locks the
     * Artist. Does nothing when the MBID no longer belongs to that Artist.
     *
     * @param array<string, string> $ids
     * @param array<string, mixed> $profile
     */
    public function reconcile(Uuid $artistId, string $mbid, array $ids, array $profile): void;
}
