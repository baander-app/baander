<?php

declare(strict_types=1);

namespace App\Activity\Application\Command;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class RecordPlayCommand
{
    public function __construct(
        private Uuid $userId,
        private ?Uuid $songId = null,
        private ?Uuid $albumId = null,
        private ?Uuid $artistId = null,
        private ?Uuid $movieId = null,
        private ?string $platform = null,
        private ?string $player = null,
        private ?DateTimeImmutable $playedAt = null,
        private ?Uuid $playId = null,
    ) {
    }

    public function getUserId(): Uuid { return $this->userId; }
    public function getSongId(): ?Uuid { return $this->songId; }
    public function getAlbumId(): ?Uuid { return $this->albumId; }
    public function getArtistId(): ?Uuid { return $this->artistId; }
    public function getMovieId(): ?Uuid { return $this->movieId; }
    public function getPlatform(): ?string { return $this->platform; }
    public function getPlayer(): ?string { return $this->player; }
    public function getPlayedAt(): ?DateTimeImmutable { return $this->playedAt; }
    /** The same one each time the client sends this play; null when it sends it once. */
    public function getPlayId(): ?Uuid { return $this->playId; }
}
