<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\PodcastCoverStoreInterface;
use App\SpokenAudio\Application\Port\PodcastSidecarsInterface;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/** Keeps one image for each different picture of a show, because most programs write that of the show into every episode. */
final readonly class PodcastCovers
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastCoverStoreInterface $store,
        private PodcastSidecarsInterface $sidecars,
        private AudioFileReaderInterface $reader,
        private LibraryMediaFilesInterface $mediaFiles,
        private CoverImages $covers,
        private ImagePortInterface $images,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {}

    /**
     * Shows the pictures of the episodes, and for the show that of its folder, or else the one that most
     * episodes carry, unless a cover was chosen.
     *
     * @param string $root the library's folder
     */
    public function refresh(string $root, Uuid $showId): void
    {
        $show = $this->podcasts->findShow($showId);
        if ($show === null) {
            return;
        }
        $this->refreshEpisodesOf($show->getLibraryId(), $showId);
        if (!$show->isLocked(ShowField::Cover)) {
            $this->attempt($show->getFolder(), fn () => $this->refreshShow($root, $show));
        }
    }

    /** Shows the pictures of the episodes alone, for a show that has its own from elsewhere. */
    public function refreshEpisodesOf(Uuid $libraryId, Uuid $showId): void
    {
        foreach ($this->store->findPicturesWithoutImage($showId) as $hash => $path) {
            $this->attempt($path, fn () => $this->refreshEpisodes($libraryId, $showId, (string) $hash, $path));
        }
    }

    /**
     * A picture that cannot be stored holds up neither the others nor the import, which would fail for good.
     * The next import of the show tries it again.
     *
     * @param callable(): void $store
     */
    private function attempt(?string $path, callable $store): void
    {
        try {
            $store();
        } catch (Throwable $failure) {
            $this->logger->error('Failed to store a picture of a podcast.', ['path' => $path, 'exception' => $failure]);
        }
    }

    private function refreshEpisodes(Uuid $libraryId, Uuid $showId, string $hash, string $path): void
    {
        $image = $this->store->findImage($showId, $hash);
        $picture = $image === null ? $this->episodePicture($libraryId, $path) : null;
        if ($image === null && $picture?->hash() !== $hash) {
            return;
        }
        $this->write($libraryId, $showId, $picture, function (?Uuid $stored) use ($showId, $hash, $image): bool {
            $shown = $stored ?? $image;

            return $shown !== null && $this->store->showInEpisodes($showId, $hash, $shown) > 0;
        });
    }

    /** Shows a picture that an administrator chose, for good. */
    public function choose(PodcastShow $show, CoverPicture $picture): void
    {
        $this->replace($show, $picture, static fn (): bool => true, static function (PodcastShow $show, ?Uuid $image): void {
            $show->chooseCover($image ?? throw new LogicException('A chosen cover has an image.'));
        });
    }

    /** Shows the picture that the feed of the show names, unless a cover was chosen. */
    public function follow(PodcastShow $show, CoverPicture $picture): void
    {
        $hash = $picture->hash();
        $this->replace(
            $show,
            $picture,
            static fn (PodcastShow $show): bool => !$show->isLocked(ShowField::Cover) && ($show->getCoverHash() !== $hash || $show->getCoverImageId() === null),
            static function (PodcastShow $show, ?Uuid $image) use ($hash): void {
                $show->showCover($image, $hash);
            },
        );
    }

    /** Removes those of the images that no episode and no show shows any more, after the commit. */
    public function removeUnused(Uuid ...$imageIds): void
    {
        $unused = array_values($imageIds) |> $this->store->findUnused(...);
        $this->covers->remove(...$unused);
    }

    private function refreshShow(string $root, PodcastShow $show): void
    {
        $folder = $show->getFolder();
        $picture = $folder === null ? null : $this->sidecars->showPicture($show->getLibraryId(), rtrim("{$root}/{$folder}", '/')) |> CoverPicture::of(...);
        $hash = $picture?->hash() ?? $this->podcasts->survey($show->getId())->coverHash;
        $shared = $hash === null ? null : $this->store->findImage($show->getId(), $hash);
        // The picture of an episode can have become unreadable since it was digested.
        $hash = $shared === null && $picture === null ? null : $hash;
        if ($hash === $show->getCoverHash() && ($hash === null) === ($show->getCoverImageId() === null)) {
            return;
        }
        $this->replace(
            $show,
            $shared === null ? $picture : null,
            static fn (PodcastShow $show): bool => !$show->isLocked(ShowField::Cover),
            static function (PodcastShow $show, ?Uuid $image) use ($shared, $hash): void {
                $show->showCover($image ?? $shared, $hash);
            },
        );
    }

    /**
     * @param ?CoverPicture                       $picture  one to store
     * @param callable(PodcastShow): bool         $isWanted asked under the lock, because a cover can have been chosen in the meantime
     * @param callable(PodcastShow, ?Uuid): void  $change   gets the image of the picture
     */
    private function replace(PodcastShow $show, ?CoverPicture $picture, callable $isWanted, callable $change): void
    {
        $former = null;
        $this->write($show->getLibraryId(), $show->getId(), $picture, function (?Uuid $image) use ($show, $isWanted, $change, &$former): bool {
            $locked = $this->podcasts->findShow($show->getId());
            if ($locked === null || !$isWanted($locked)) {
                return false;
            }
            $former = $locked->getCoverImageId();
            $change($locked, $image);
            $this->podcasts->saveShow($locked);

            return true;
        });
        if ($former !== null) {
            $this->removeUnused($former);
        }
    }

    /**
     * Stores a picture together with what shows it.
     *
     * @param callable(?Uuid): bool $use gets the image, and answers whether anything shows it
     */
    private function write(Uuid $libraryId, Uuid $showId, ?CoverPicture $picture, callable $use): void
    {
        $image = $picture === null ? null : $this->covers->store($libraryId, $picture, 'podcast');
        try {
            $isUsed = $this->transaction->run(function () use ($libraryId, $showId, $image, $use): bool {
                $this->podcasts->lockShow($libraryId, $showId);
                if ($image !== null) {
                    $this->images->save($image);
                }
                $isUsed = $use($image?->getId());
                if (!$isUsed && $image !== null) {
                    $this->images->delete($image);
                }

                return $isUsed;
            });
        } catch (Throwable $failure) {
            $this->covers->discard($image);

            throw $failure;
        }
        if (!$isUsed) {
            $this->covers->discard($image);
        }
    }

    private function episodePicture(Uuid $libraryId, string $path): ?CoverPicture
    {
        $beside = $this->sidecars->episodePicture($libraryId, $path) |> CoverPicture::of(...);
        $path = $beside === null ? $this->mediaFiles->realPath($libraryId, $path) : null;

        return $beside ?? ($path === null ? null : $this->reader->picture($path) |> CoverPicture::of(...));
    }
}
