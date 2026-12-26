<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Inserts a bare catalog row of each kind through the test's entity manager and answers its ID. */
trait InsertsCatalogItems
{
    private function library(): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO libraries (id, public_id, slug, name, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, 'Rock', ?, 'music', 0, clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), 'rock-' . bin2hex(random_bytes(4)), '/music/' . bin2hex(random_bytes(4))],
        );

        return $id;
    }

    private function album(Uuid $library): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Abbey Road', 'album', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $library->toString()],
        );

        return $id;
    }

    private function song(): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Something', ?, 1000000, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $this->album($this->library())->toString(), '/music/' . $id->toString() . '.flac'],
        );

        return $id;
    }

    private function artist(): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO artists (id, public_id, name, created_at, updated_at) VALUES (?, ?, 'The Beatles', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString()],
        );

        return $id;
    }

    private function movie(): Uuid
    {
        $id = Uuid::v7();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO movies (id, public_id, library_id, title, created_at, updated_at) VALUES (?, ?, ?, 'Yellow Submarine', clock_timestamp(), clock_timestamp())",
            [$id->toString(), (new PublicId())->toString(), $this->library()->toString()],
        );

        return $id;
    }
}
