<?php

declare(strict_types=1);

namespace App\Catalog\Application\QueryHandler\Album;

use App\Catalog\Application\Port\AlbumDuplicatePortInterface;
use App\Catalog\Application\Query\Album\ListAlbumDuplicatesQuery;
use App\Catalog\Domain\ValueObject\DuplicateGroup;
use App\Library\Application\Port\LibraryTypeLookupInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Only administrators and the console ask, and both see every library. */
final readonly class ListAlbumDuplicatesHandler
{
    public function __construct(
        private LibraryTypeLookupInterface $libraries,
        private AlbumDuplicatePortInterface $duplicates,
    ) {
    }

    /**
     * @return DuplicateGroup[]
     *
     * @throws NotFoundException when no library has the public ID or slug
     */
    #[AsMessageHandler]
    public function __invoke(ListAlbumDuplicatesQuery $query): array
    {
        return $this->duplicates->findDuplicates(
            $this->libraries->resolveId($query->library, LibraryReadScope::unrestricted()),
        );
    }
}
