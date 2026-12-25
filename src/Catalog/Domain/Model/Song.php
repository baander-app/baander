<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Catalog\Domain\ValueObject\MatchedSongField;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class Song
{
    /** @var string[] */
    private const LOCKABLE_FIELDS = [
        'title', 'track', 'disc', 'year', 'comment', 'lyrics', 'explicit',
    ];

    /** The fields a retag takes from the file's tags that a match can set too; each case's value names the lockable field. */
    private const array TAG_FIELDS = [MatchedSongField::Title, MatchedSongField::Track, MatchedSongField::Disc, MatchedSongField::Year];

    private function __construct(
        private SongState $state,
    ) {
    }

    /**
     * Create a new Song aggregate root.
     */
    public static function create(
        Uuid $album,
        string $title,
        string $path,
        int $size,
        string $mimeType,
        ?float $length = null,
        ?string $lyrics = null,
        ?int $track = null,
        ?int $disc = null,
        ?int $year = null,
        ?string $comment = null,
        ?string $hash = null,
        ?int $bitrate = null,
        ?int $sampleRate = null,
        ?int $channels = null,
        ?string $codec = null,
        bool $explicit = false,
        ?string $containerFormat = null,
        ?int $streamIndex = null,
    ): self {
        if ($streamIndex !== null && $streamIndex < 0) {
            throw new InvalidArgumentException('Audio stream index must be non-negative.');
        }

        if (trim($title) === '') {
            throw new InvalidArgumentException('Song title cannot be empty.');
        }

        if (trim($path) === '') {
            throw new InvalidArgumentException('Song path cannot be empty.');
        }

        if ($size < 0) {
            throw new InvalidArgumentException('Song size must be non-negative.');
        }

        return new self(new SongState(
            id: new Uuid(),
            publicId: new PublicId(),
            album: $album,
            title: $title,
            path: $path,
            size: $size,
            mimeType: $mimeType,
            length: $length,
            lyrics: $lyrics,
            track: $track,
            disc: $disc,
            year: $year,
            comment: $comment,
            hash: $hash,
            bitrate: $bitrate,
            sampleRate: $sampleRate,
            channels: $channels,
            codec: $codec,
            explicit: $explicit,
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
            containerFormat: $containerFormat,
            streamIndex: $streamIndex,
        ));
    }

    /**
     * Reconstitute a Song from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(SongState $state): self
    {
        return new self($state);
    }

    /**
     * Update song metadata fields. A null field stays as it is. A field a match set that this edit
     * gives another value is no longer matched: the edit replaced the match's value, so a later
     * retag treats the field as it treats any other.
     *
     * @throws InvalidArgumentException when a given field is locked or the title is empty; nothing changes then
     */
    public function updateMetadata(
        ?string $title = null,
        ?int $track = null,
        ?int $disc = null,
        ?int $year = null,
        ?string $comment = null,
        ?string $lyrics = null,
        ?bool $explicit = null,
    ): void {
        LockedFields::assertUnlocked($this->state->lockedFields, [
            'title' => $title,
            'track' => $track,
            'disc' => $disc,
            'year' => $year,
            'comment' => $comment,
            'lyrics' => $lyrics,
            'explicit' => $explicit,
        ]);

        if ($title !== null && trim($title) === '') {
            throw new InvalidArgumentException('Song title cannot be empty.');
        }
        $replaced = array_filter([
            MatchedSongField::Title->value => $title !== null && trim($title) !== $this->state->title,
            MatchedSongField::Track->value => $track !== null && $track !== $this->state->track,
            MatchedSongField::Disc->value => $disc !== null && $disc !== $this->state->disc,
            MatchedSongField::Year->value => $year !== null && $year !== $this->state->year,
        ]) |> array_keys(...) |> (static fn (array $fields): array => array_map(MatchedSongField::from(...), $fields));

        if ($title !== null) {
            $this->state->title = trim($title);
        }

        $this->state->track = $track ?? $this->state->track;
        $this->state->disc = $disc ?? $this->state->disc;
        $this->state->year = $year ?? $this->state->year;
        $this->state->comment = $comment ?? $this->state->comment;
        if ($lyrics !== null && $lyrics !== $this->state->lyrics) {
            $this->state->lyrics = $lyrics;
            $this->state->lyricsFromFile = false;
        }

        if ($explicit !== null) {
            $this->state->explicit = $explicit;
        }

        $this->forgetMatchedFields(...$replaced);
    }

    /**
     * Give the song the text of the lyrics file beside it, when it has no lyrics or still has those
     * the file held before. Edited lyrics and a locked lyrics field stay, and so do the lyrics of a
     * song whose file is gone or blank. Lyrics equal to the text count as the file's from now on.
     *
     * @return bool whether the song changed
     */
    public function takeLyricsFile(?string $text): bool
    {
        if (($text ?? '') === '' || $this->isFieldLocked('lyrics')) {
            return false;
        }
        $sameText = $this->state->lyrics === $text;
        if ($sameText && $this->state->lyricsFromFile) {
            return false;
        }
        $edited = ($this->state->lyrics ?? '') !== '' && !$this->state->lyricsFromFile;
        if ($edited && !$sameText) {
            return false;
        }
        $this->state->lyrics = $text;
        $this->state->lyricsFromFile = true;

        return true;
    }

    /**
     * Record that the song's artist credits were changed by hand. Credits a match set are no longer
     * matched then, so a later retag replaces them with the credits its tags give, as it replaces
     * any hand-made credits.
     *
     * @return bool whether the song changed: its credits were matched until now
     */
    public function creditsChangedByHand(): bool
    {
        if (!$this->isFieldMatched(MatchedSongField::Credits)) {
            return false;
        }
        $this->forgetMatchedFields(MatchedSongField::Credits);

        return true;
    }

    /**
     * Take the tag fields of the song's file after the file was retagged. A locked field keeps its
     * value. A field a match set keeps its value unless the tags carry one; that value replaces it,
     * and the field is no longer matched. Every other field takes the given value, so a field the
     * tags no longer carry is cleared, or takes the title or track number the caller read from the
     * file name instead. Lyrics and the explicit flag do not come from these tags and stay as they are.
     *
     * @param list<MatchedSongField> $tagged the fields the tags carry themselves, rather than the caller taking them from the file name
     *
     * @throws InvalidArgumentException when the title is empty; nothing changes then
     */
    public function updateFromTags(string $title, ?int $track, ?int $disc, ?int $year, ?string $comment, array $tagged): void
    {
        if (trim($title) === '') {
            throw new InvalidArgumentException('Song title cannot be empty.');
        }

        $taken = array_filter(self::TAG_FIELDS, fn (MatchedSongField $field): bool => $this->takesTag($field, $tagged));
        $takes = static fn (MatchedSongField $field): bool => in_array($field, $taken, true);
        if ($takes(MatchedSongField::Title)) {
            $this->state->title = trim($title);
        }
        if ($takes(MatchedSongField::Track)) {
            $this->state->track = $track;
        }
        if ($takes(MatchedSongField::Disc)) {
            $this->state->disc = $disc;
        }
        if ($takes(MatchedSongField::Year)) {
            $this->state->year = $year;
        }
        if (!$this->isFieldLocked('comment')) {
            $this->state->comment = $comment;
        }

        $this->forgetMatchedFields(...$taken);
    }

    /**
     * Whether a retag sets the field: it is unlocked, and either no match set it or the tags carry
     * a value for it.
     *
     * @param list<MatchedSongField> $tagged
     */
    private function takesTag(MatchedSongField $field, array $tagged): bool
    {
        return !$this->isFieldLocked($field->value)
            && (!$this->isFieldMatched($field) || in_array($field, $tagged, true));
    }

    public function updateSourcePath(string $path): void
    {
        if (trim($path) === '') {
            throw new InvalidArgumentException('Song path cannot be empty.');
        }

        $this->state->path = $path;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Update audio file metadata (bitrate, sample rate, etc.).
     */
    public function updateAudioMetadata(
        ?int $size = null,
        ?string $mimeType = null,
        ?float $length = null,
        ?string $hash = null,
        ?int $bitrate = null,
        ?int $sampleRate = null,
        ?int $channels = null,
        ?string $codec = null,
        ?string $containerFormat = null,
        ?int $streamIndex = null,
    ): void {
        if ($streamIndex !== null && $streamIndex < 0) {
            throw new InvalidArgumentException('Audio stream index must be non-negative.');
        }
        if ($size !== null) {
            $this->state->size = $size;
        }

        if ($mimeType !== null) {
            $this->state->mimeType = $mimeType;
        }

        $this->state->length = $length ?? $this->state->length;
        $this->state->hash = $hash ?? $this->state->hash;
        $this->state->bitrate = $bitrate ?? $this->state->bitrate;
        $this->state->sampleRate = $sampleRate ?? $this->state->sampleRate;
        $this->state->channels = $channels ?? $this->state->channels;
        $this->state->codec = $codec ?? $this->state->codec;
        $this->state->containerFormat = $containerFormat ?? $this->state->containerFormat;
        $this->state->streamIndex = $streamIndex ?? $this->state->streamIndex;

        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Replace the length measured from the audio; null clears a length the audio no longer yields.
     */
    public function updateLength(?float $length): void
    {
        $this->state->length = $length;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Update audio analysis features.
     */
    public function updateAudioFeatures(
        ?float $energy = null,
        ?float $danceability = null,
        ?float $valence = null,
        ?float $acousticness = null,
        ?float $instrumentalness = null,
        ?float $liveness = null,
        ?float $spechiness = null,
        ?float $loudness = null,
    ): void {
        $this->state->energy = $energy ?? $this->state->energy;
        $this->state->danceability = $danceability ?? $this->state->danceability;
        $this->state->valence = $valence ?? $this->state->valence;
        $this->state->acousticness = $acousticness ?? $this->state->acousticness;
        $this->state->instrumentalness = $instrumentalness ?? $this->state->instrumentalness;
        $this->state->liveness = $liveness ?? $this->state->liveness;
        $this->state->spechiness = $spechiness ?? $this->state->spechiness;
        $this->state->loudness = $loudness ?? $this->state->loudness;

        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function updateExternalIds(
        ?string $mbid = null,
        ?string $discogsId = null,
        ?string $spotifyId = null,
    ): void {
        $this->state->mbid = $mbid ?? $this->state->mbid;
        $this->state->discogsId = $discogsId ?? $this->state->discogsId;
        $this->state->spotifyId = $spotifyId ?? $this->state->spotifyId;

        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Record that a MusicBrainz match set these parts of the song. Each part is listed once.
     */
    public function recordMatchedFields(MatchedSongField ...$fields): void
    {
        $this->state->matchedFields = [...$this->state->matchedFields, ...array_column($fields, 'value')]
            |> array_unique(...)
            |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Forget that a match set these parts of the song, once tags or an edit replaced them.
     */
    public function forgetMatchedFields(MatchedSongField ...$fields): void
    {
        $this->state->matchedFields = array_diff($this->state->matchedFields, array_column($fields, 'value'))
            |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isFieldMatched(MatchedSongField $field): bool
    {
        return in_array($field->value, $this->state->matchedFields, true);
    }

    /**
     * @return list<MatchedSongField> the parts of the song a match set, in the order they were recorded
     */
    public function getMatchedFields(): array
    {
        return array_map(MatchedSongField::from(...), $this->state->matchedFields);
    }

    /**
     * Record that a match compared the song with its album's release, paired or not. A matched
     * album's later matches pair only the songs no match has compared yet.
     */
    public function markMatchChecked(DateTimeImmutable $checkedAt): void
    {
        $this->state->matchCheckedAt = $checkedAt;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** When a match last compared the song with its album's release; null while none has. */
    public function getMatchCheckedAt(): ?DateTimeImmutable
    {
        return $this->state->matchCheckedAt;
    }

    public function lockField(string $field): void
    {
        LockedFields::assertLockable(self::LOCKABLE_FIELDS, $field, 'lock');

        if (!in_array($field, $this->state->lockedFields, true)) {
            $this->state->lockedFields[] = $field;
            $this->state->updatedAt = new DateTimeImmutable();
        }
    }

    public function unlockField(string $field): void
    {
        LockedFields::assertLockable(self::LOCKABLE_FIELDS, $field, 'unlock');

        $this->state->lockedFields = array_values(array_filter(
            $this->state->lockedFields,
            static fn(string $f): bool => $f !== $field,
        ));
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isFieldLocked(string $field): bool
    {
        return in_array($field, $this->state->lockedFields, true);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getAlbumId(): Uuid
    {
        return $this->state->album;
    }

    /**
     * Move the song to a different album (used by album merge). The song keeps its recording ID and
     * the parts a match set, and no longer counts as compared with a release: the match that
     * compared it knew another album, so the new album's next match compares it with its own.
     */
    public function moveToAlbum(Uuid $albumId): void
    {
        $this->state->album = $albumId;
        $this->state->matchCheckedAt = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getAlbumPublicId(): ?PublicId
    {
        return $this->state->albumPublicId;
    }

    public function getTitle(): string
    {
        return $this->state->title;
    }

    public function getPath(): string
    {
        return $this->state->path;
    }

    public function getSize(): int
    {
        return $this->state->size;
    }

    public function getMimeType(): string
    {
        return $this->state->mimeType;
    }

    public function getLength(): ?float
    {
        return $this->state->length;
    }

    public function getLyrics(): ?string
    {
        return $this->state->lyrics;
    }

    public function getTrack(): ?int
    {
        return $this->state->track;
    }

    public function getDisc(): ?int
    {
        return $this->state->disc;
    }

    public function getYear(): ?int
    {
        return $this->state->year;
    }

    public function getComment(): ?string
    {
        return $this->state->comment;
    }

    public function getHash(): ?string
    {
        return $this->state->hash;
    }

    public function getBitrate(): ?int
    {
        return $this->state->bitrate;
    }

    public function getSampleRate(): ?int
    {
        return $this->state->sampleRate;
    }

    public function getChannels(): ?int
    {
        return $this->state->channels;
    }

    public function getContainerFormat(): ?string
    {
        return $this->state->containerFormat;
    }

    public function getStreamIndex(): ?int
    {
        return $this->state->streamIndex;
    }

    public function getCodec(): ?string
    {
        return $this->state->codec;
    }

    public function isExplicit(): bool
    {
        return $this->state->explicit;
    }

    public function getEnergy(): ?float
    {
        return $this->state->energy;
    }

    public function getDanceability(): ?float
    {
        return $this->state->danceability;
    }

    public function getValence(): ?float
    {
        return $this->state->valence;
    }

    public function getAcousticness(): ?float
    {
        return $this->state->acousticness;
    }

    public function getInstrumentalness(): ?float
    {
        return $this->state->instrumentalness;
    }

    public function getLiveness(): ?float
    {
        return $this->state->liveness;
    }

    public function getSpechiness(): ?float
    {
        return $this->state->spechiness;
    }

    public function getLoudness(): ?float
    {
        return $this->state->loudness;
    }

    public function getMbid(): ?string
    {
        return $this->state->mbid;
    }

    public function getDiscogsId(): ?string
    {
        return $this->state->discogsId;
    }

    public function getSpotifyId(): ?string
    {
        return $this->state->spotifyId;
    }

    /**
     * @return string[]
     */
    public function getLockedFields(): array
    {
        return $this->state->lockedFields;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    public function getState(): SongState
    {
        return $this->state;
    }
}
