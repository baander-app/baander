<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Artist;
use App\Catalog\Domain\Model\Song;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use LogicException;

/**
 * @phpstan-import-type MovieRow from MemberVideoCatalogReadInterface
 */
final readonly class MemberLove implements MemberLoveInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private LovePortInterface $loves,
        private SongPortInterface $songs,
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
        private MoviePortInterface $movies,
        private MovieDiscoveryReadInterface $movieRows,
        private TransactionPortInterface $transaction,
    ) {}

    public function loved(Uuid $member, LoveKind $kind, LibraryReadScope $scope, SearchOptions $options): SearchResult
    {
        $items = [];
        $total = 0;
        $offset = 0;
        do {
            $loved = $this->loves->page($member, $kind, $offset, self::BATCH_SIZE);
            foreach ($this->visibleByIds($member, $kind, $scope, $loved) as $item) {
                if ($total >= $options->getOffset() && count($items) < $options->getLimit()) {
                    $items[] = $item;
                }
                ++$total;
            }
            $offset += count($loved);
        } while (count($loved) === self::BATCH_SIZE);

        return SearchResult::create($items, $total);
    }

    public function state(Uuid $member, LoveKind $kind, LibraryReadScope $scope, array $items): array
    {
        $visible = $this->visibleByPublicIds($member, $kind, $scope, $items);
        if ($visible === []) {
            return [];
        }
        $loved = $this->loves->lovedAt($member, $kind, array_values($visible));

        return array_map(static fn (Uuid $id): bool => isset($loved[$id->toString()]), $visible);
    }

    public function set(Uuid $member, LoveKind $kind, LibraryReadScope $scope, PublicId $item, bool $loved): void
    {
        $id = $this->visibleByPublicIds($member, $kind, $scope, [$item])[$item->toString()] ?? throw self::notFound($kind);
        if (!$loved) {
            $this->loves->unset($member, $kind, $id);

            return;
        }
        $this->transaction->run(function () use ($member, $kind, $id): void {
            if (!$this->lock($kind, $id)) {
                throw self::notFound($kind);
            }
            $this->loves->set($member, $kind, $id);
        });
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Song|Album|Artist>|list<MovieRow> the items among $ids the scope can read, in the order of $ids
     */
    private function visibleByIds(Uuid $member, LoveKind $kind, LibraryReadScope $scope, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        if ($kind === LoveKind::Movie) {
            return $this->movieRows->moviesByIds($ids, $scope, $member);
        }
        $visible = match ($kind) {
            LoveKind::Song => $this->songs->findVisibleByUuids($ids, $scope),
            LoveKind::Album => $this->albums->findVisibleByUuids($ids, $scope),
            LoveKind::Artist => $this->artists->findVisibleByUuids($ids, $scope),
            LoveKind::Publication, LoveKind::Book => throw self::keptElsewhere(),
        };

        return array_map(static fn (Uuid $id): Song|Album|Artist|null => $visible[$id->toString()] ?? null, $ids)
            |> array_filter(...)
            |> array_values(...);
    }

    /**
     * @param list<PublicId> $items
     *
     * @return array<string, Uuid> the ID of each item the scope can read, by its public ID
     */
    private function visibleByPublicIds(Uuid $member, LoveKind $kind, LibraryReadScope $scope, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $visible = match ($kind) {
            LoveKind::Song => $this->songs->findVisibleByPublicIds($items, $scope),
            LoveKind::Album => $this->albums->findVisibleByPublicIds($items, $scope),
            LoveKind::Artist => $this->artists->findVisibleByPublicIds($items, $scope),
            LoveKind::Movie => array_column($this->movieRows->moviesByPublicIds($items, $scope, $member), 'movie'),
            LoveKind::Publication, LoveKind::Book => throw self::keptElsewhere(),
        };
        $ids = [];
        foreach ($visible as $item) {
            $ids[$item->getPublicId()->toString()] = $item->getId();
        }

        return $ids;
    }

    private function lock(LoveKind $kind, Uuid $id): bool
    {
        return match ($kind) {
            LoveKind::Song => $this->songs->lockForMark($id),
            LoveKind::Album => $this->albums->lockForMark($id),
            LoveKind::Artist => $this->artists->lockForMark($id),
            LoveKind::Movie => $this->movies->lockForMark($id),
            LoveKind::Publication, LoveKind::Book => throw self::keptElsewhere(),
        };
    }

    private static function keptElsewhere(): LogicException
    {
        return new LogicException('The catalog has no magazine titles and no books; Reading and Books set and list the loves of them.');
    }

    private static function notFound(LoveKind $kind): NotFoundException
    {
        return new NotFoundException($kind->name . ' not found.');
    }
}
