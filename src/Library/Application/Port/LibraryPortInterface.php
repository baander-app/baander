<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface LibraryPortInterface
{
    /** @return Library[] */
    public function findVisible(LibraryReadScope $scope, ?LibraryType $type = null): array;

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?Library;

    public function findVisibleBySlug(LibrarySlug $slug, LibraryReadScope $scope): ?Library;

    public function save(Library $library): void;

    public function findByPublicId(PublicId $publicId): ?Library;

    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?Library;

    public function findByUuid(Uuid $uuid): ?Library;

    public function findBySlug(LibrarySlug $slug): ?Library;

    /**
     * @return Library[]
     */
    public function findByType(LibraryType $type): array;

    /**
     * @return Library[]
     */
    public function findAllOrdered(): array;

    /**
     * @return Library[]
     */
    public function findAccessibleByUser(Uuid $userId): array;

    /** Deletes the library with its titles in many short transactions, so the caller has none open. */
    public function delete(Library $library): void;
}
