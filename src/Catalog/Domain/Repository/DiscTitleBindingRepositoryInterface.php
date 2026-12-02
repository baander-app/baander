<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Shared\Domain\Model\Uuid;

interface DiscTitleBindingRepositoryInterface
{
    /** @return array<string, BoundDiscTitle> the backup's bound titles, keyed by title key */
    public function findBoundByBackup(Uuid $discBackupId): array;

    /**
     * @param list<Uuid> $videoIds
     * @return array<string, BoundDiscTitle> the given Videos that are disc titles, keyed by video UUID
     */
    public function findBoundByVideoIds(array $videoIds): array;

    public function findBoundByTitle(Uuid $discBackupId, string $titleKey): ?BoundDiscTitle;

    /** Inserts a binding or records its new source revision; the title's Video never changes. */
    public function save(DiscTitleBinding $binding): void;

    /**
     * Saves each binding as {@see save()} does, in one statement. A Video bound to another title
     * fails the write.
     *
     * @param list<DiscTitleBinding> $bindings
     */
    public function saveAll(array $bindings): void;
}
