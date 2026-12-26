<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Activity\Application\Port\RatingKind;
use App\Activity\Application\Port\RatingPortInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MemberRatingInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class MemberRating implements MemberRatingInterface
{
    public function __construct(
        private RatingPortInterface $ratings,
        private SongPortInterface $songs,
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
        private TransactionPortInterface $transaction,
    ) {
    }

    #[\Override]
    public function rate(Uuid $member, LibraryReadScope $scope, PublicId $item, int $rating): void
    {
        [$kind, $id] = $this->find($item, $scope);
        if ($rating === 0) {
            $this->ratings->unset($member, $kind, $id);

            return;
        }
        $this->transaction->run(function () use ($member, $kind, $id, $rating): void {
            if (!$this->lock($kind, $id)) {
                throw self::notFound();
            }
            $this->ratings->set($member, $kind, $id, $rating);
        });
    }

    /** @return array{RatingKind, Uuid} */
    private function find(PublicId $item, LibraryReadScope $scope): array
    {
        $song = $this->songs->findVisibleByPublicId($item, $scope);
        if ($song !== null) {
            return [RatingKind::Song, $song->getId()];
        }
        $album = $this->albums->findVisibleByPublicId($item, $scope);
        if ($album !== null) {
            return [RatingKind::Album, $album->getId()];
        }
        $artist = $this->artists->findVisibleByPublicId($item, $scope) ?? throw self::notFound();

        return [RatingKind::Artist, $artist->getId()];
    }

    private function lock(RatingKind $kind, Uuid $id): bool
    {
        return match ($kind) {
            RatingKind::Song => $this->songs->lockForMark($id),
            RatingKind::Album => $this->albums->lockForMark($id),
            RatingKind::Artist => $this->artists->lockForMark($id),
        };
    }

    private static function notFound(): NotFoundException
    {
        return new NotFoundException('The item to rate was not found.');
    }
}
