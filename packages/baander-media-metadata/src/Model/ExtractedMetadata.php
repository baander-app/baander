<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Model;

final class ExtractedMetadata
{
    /** @var list<CoverArt> */
    private array $pictures = [];
    /** @var list<string> */
    private array $artists = [];
    /** @var list<string> */
    private array $individualArtists = [];
    /** @var list<string> */
    private array $albumArtists = [];
    /** @var list<string> */
    private array $mbArtistIds = [];
    /** @var list<string> */
    private array $mbAlbumArtistIds = [];
    private ?string $barcode = null;
    /** @var list<string> */
    private array $catalogNumbers = [];
    /** @var list<string> */
    private array $narrators = [];
    private ?string $series = null;
    private ?string $seriesPlace = null;
    private ?string $subtitle = null;
    private ?string $publisher = null;
    private ?string $longDescription = null;
    private ?string $releasedAt = null;
    private ?string $asin = null;
    private ?string $isbn = null;
    private ?int $season = null;
    private ?int $episode = null;
    private ?string $feedUrl = null;
    private ?string $episodeId = null;
    /** @var list<Chapter> */
    private array $chapters = [];

    public function __construct(
        private ?string $title = null,
        private ?string $album = null,
        ?string $artist = null,
        ?string $albumArtist = null,
        private ?int $trackNumber = null,
        private ?int $discNumber = null,
        private ?int $year = null,
        /** @var string[] */
        private array $genre = [],
        private ?string $comment = null,
        private ?string $composer = null,
        private ?int $bpm = null,
        private ?float $duration = null,
        private ?int $bitrate = null,
        private ?int $sampleRate = null,
        private ?int $channels = null,
        private ?string $mbid = null,
        private ?string $mbAlbumId = null,
        ?string $mbArtistId = null,
        /** @var string[] */
        private array $coverArt = [],
    ) {
        $this->setArtist($artist);
        $this->setAlbumArtist($albumArtist);
        $this->setMbArtistId($mbArtistId);

        if (empty($this->genre)) {
            $this->genre = [];
        }

        if (empty($this->coverArt)) {
            $this->coverArt = [];
        }
    }

    // Builder-style setters
    public function setTitle(?string $title): self
    {
        $this->title = $title;
        return $this;
    }

    public function setAlbum(?string $album): self
    {
        $this->album = $album;
        return $this;
    }

    public function setArtist(?string $artist): self
    {
        return $this->setArtists(self::single($artist));
    }

    /** @param list<string> $artists every artist value, in tag order */
    public function setArtists(array $artists): self
    {
        $this->artists = $artists;
        return $this;
    }

    /** @param list<string> $individualArtists each artist named on its own, as the ARTISTS tag lists them, in tag order */
    public function setIndividualArtists(array $individualArtists): self
    {
        $this->individualArtists = $individualArtists;
        return $this;
    }

    public function setAlbumArtist(?string $albumArtist): self
    {
        return $this->setAlbumArtists(self::single($albumArtist));
    }

    /** @param list<string> $albumArtists every album-artist value, in tag order */
    public function setAlbumArtists(array $albumArtists): self
    {
        $this->albumArtists = $albumArtists;
        return $this;
    }

    public function setTrackNumber(?int $trackNumber): self
    {
        $this->trackNumber = $trackNumber;
        return $this;
    }

    public function setDiscNumber(?int $discNumber): self
    {
        $this->discNumber = $discNumber;
        return $this;
    }

    public function setYear(?int $year): self
    {
        $this->year = $year;
        return $this;
    }

    /** @param string[] $genre */
    public function setGenre(array $genre): self
    {
        $this->genre = $genre;
        return $this;
    }

    public function setComment(?string $comment): self
    {
        $this->comment = $comment;
        return $this;
    }

    public function setComposer(?string $composer): self
    {
        $this->composer = $composer;
        return $this;
    }

    public function setBpm(?int $bpm): self
    {
        $this->bpm = $bpm;
        return $this;
    }

    public function setDuration(?float $duration): self
    {
        $this->duration = $duration;
        return $this;
    }

    public function setBitrate(?int $bitrate): self
    {
        $this->bitrate = $bitrate;
        return $this;
    }

    public function setSampleRate(?int $sampleRate): self
    {
        $this->sampleRate = $sampleRate;
        return $this;
    }

    public function setChannels(?int $channels): self
    {
        $this->channels = $channels;
        return $this;
    }

    public function setMbid(?string $mbid): self
    {
        $this->mbid = $mbid;
        return $this;
    }

    public function setMbAlbumId(?string $mbAlbumId): self
    {
        $this->mbAlbumId = $mbAlbumId;
        return $this;
    }

    public function setMbArtistId(?string $mbArtistId): self
    {
        return $this->setMbArtistIds(self::single($mbArtistId));
    }

    /** @param list<string> $mbArtistIds every MusicBrainz artist ID, in tag order */
    public function setMbArtistIds(array $mbArtistIds): self
    {
        $this->mbArtistIds = $mbArtistIds;
        return $this;
    }

    /** @param list<string> $mbAlbumArtistIds every MusicBrainz album-artist ID, in tag order */
    public function setMbAlbumArtistIds(array $mbAlbumArtistIds): self
    {
        $this->mbAlbumArtistIds = $mbAlbumArtistIds;
        return $this;
    }

    /** @param string[] $coverArt */
    public function setCoverArt(array $coverArt): self
    {
        $this->coverArt = $coverArt;
        return $this;
    }

    // Getters
    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getAlbum(): ?string
    {
        return $this->album;
    }

    /** The first artist value. */
    public function getArtist(): ?string
    {
        return $this->artists[0] ?? null;
    }

    /** @return list<string> */
    public function getArtists(): array
    {
        return $this->artists;
    }

    /** @return list<string> */
    public function getIndividualArtists(): array
    {
        return $this->individualArtists;
    }

    /** The first album-artist value. */
    public function getAlbumArtist(): ?string
    {
        return $this->albumArtists[0] ?? null;
    }

    /** @return list<string> */
    public function getAlbumArtists(): array
    {
        return $this->albumArtists;
    }

    public function getTrackNumber(): ?int
    {
        return $this->trackNumber;
    }

    public function getDiscNumber(): ?int
    {
        return $this->discNumber;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    /** @return string[] */
    public function getGenre(): array
    {
        return $this->genre;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getComposer(): ?string
    {
        return $this->composer;
    }

    public function getBpm(): ?int
    {
        return $this->bpm;
    }

    public function getDuration(): ?float
    {
        return $this->duration;
    }

    public function getBitrate(): ?int
    {
        return $this->bitrate;
    }

    public function getSampleRate(): ?int
    {
        return $this->sampleRate;
    }

    public function getChannels(): ?int
    {
        return $this->channels;
    }

    public function getMbid(): ?string
    {
        return $this->mbid;
    }

    public function getMbAlbumId(): ?string
    {
        return $this->mbAlbumId;
    }

    /** The MusicBrainz artist ID when the file carries exactly one, else null. */
    public function getMbArtistId(): ?string
    {
        return count($this->mbArtistIds) === 1 ? $this->mbArtistIds[0] : null;
    }

    /** @return list<string> */
    public function getMbArtistIds(): array
    {
        return $this->mbArtistIds;
    }

    /** @return list<string> */
    public function getMbAlbumArtistIds(): array
    {
        return $this->mbAlbumArtistIds;
    }

    /** The release's barcode, as the tag holds it. */
    public function setBarcode(?string $barcode): self
    {
        $this->barcode = $barcode;
        return $this;
    }

    public function getBarcode(): ?string
    {
        return $this->barcode;
    }

    /** @param list<string> $catalogNumbers every catalogue number of the release, in tag order */
    public function setCatalogNumbers(array $catalogNumbers): self
    {
        $this->catalogNumbers = $catalogNumbers;
        return $this;
    }

    /** @return list<string> */
    public function getCatalogNumbers(): array
    {
        return $this->catalogNumbers;
    }

    /** @param list<string> $narrators in tag order */
    public function setNarrators(array $narrators): self
    {
        $this->narrators = $narrators;
        return $this;
    }

    /** @return list<string> the narrators of an audiobook, or the composers of a file without a tag for them */
    public function getNarrators(): array
    {
        return $this->narrators;
    }

    public function setSeries(?string $series): self
    {
        $this->series = $series;
        return $this;
    }

    public function getSeries(): ?string
    {
        return $this->series;
    }

    public function setSeriesPlace(?string $seriesPlace): self
    {
        $this->seriesPlace = $seriesPlace;
        return $this;
    }

    /** The place in the series as a number, such as `2` or `2.5`. */
    public function getSeriesPlace(): ?string
    {
        return $this->seriesPlace;
    }

    public function setSubtitle(?string $subtitle): self
    {
        $this->subtitle = $subtitle;
        return $this;
    }

    public function getSubtitle(): ?string
    {
        return $this->subtitle;
    }

    public function setPublisher(?string $publisher): self
    {
        $this->publisher = $publisher;
        return $this;
    }

    public function getPublisher(): ?string
    {
        return $this->publisher;
    }

    public function setLongDescription(?string $longDescription): self
    {
        $this->longDescription = $longDescription;
        return $this;
    }

    public function getLongDescription(): ?string
    {
        return $this->longDescription;
    }

    public function setReleasedAt(?string $releasedAt): self
    {
        $this->releasedAt = $releasedAt;
        return $this;
    }

    /** An ISO 8601 date, with the time and its zone where the tag has them; null when the tag holds less than a day. */
    public function getReleasedAt(): ?string
    {
        return $this->releasedAt;
    }

    public function setAsin(?string $asin): self
    {
        $this->asin = $asin;
        return $this;
    }

    public function getAsin(): ?string
    {
        return $this->asin;
    }

    public function setIsbn(?string $isbn): self
    {
        $this->isbn = $isbn;
        return $this;
    }

    public function getIsbn(): ?string
    {
        return $this->isbn;
    }

    public function setSeason(?int $season): self
    {
        $this->season = $season;
        return $this;
    }

    public function getSeason(): ?int
    {
        return $this->season;
    }

    public function setEpisode(?int $episode): self
    {
        $this->episode = $episode;
        return $this;
    }

    public function getEpisode(): ?int
    {
        return $this->episode;
    }

    public function setFeedUrl(?string $feedUrl): self
    {
        $this->feedUrl = $feedUrl;
        return $this;
    }

    /** The address of the podcast's feed, or of its site where a tool put that there. */
    public function getFeedUrl(): ?string
    {
        return $this->feedUrl;
    }

    public function setEpisodeId(?string $episodeId): self
    {
        $this->episodeId = $episodeId;
        return $this;
    }

    /** The ID that the feed gives the episode. */
    public function getEpisodeId(): ?string
    {
        return $this->episodeId;
    }

    /** @param list<Chapter> $chapters as the file states them, in any order */
    public function setChapters(array $chapters): self
    {
        $this->chapters = $chapters;
        return $this;
    }

    /**
     * The chapters in the order of time. Comments and lists state no end for the last one, and any of them can lie past
     * the end of the file, so they need its length.
     *
     * @param float $length the length of the audio in seconds, as the audio probe measures it; INF keeps what lies past
     *                      the end, as in files that each list the chapters of the whole book
     *
     * @return list<Chapter>
     */
    public function getChapters(float $length): array
    {
        return Chapter::within($this->chapters, $length);
    }

    /** @return string[] */
    public function getCoverArt(): array
    {
        return $this->coverArt;
    }

    /** @param list<CoverArt> $pictures */
    public function setPictures(array $pictures): self
    {
        $this->pictures = $pictures;
        return $this;
    }

    /** @return list<CoverArt> */
    public function getPictures(): array
    {
        return $this->pictures;
    }

    public function getFrontCover(): ?CoverArt
    {
        $front = array_filter($this->pictures, fn (CoverArt $p) => $p->isCoverFront());

        return $front !== [] ? reset($front) : ($this->pictures[0] ?? null);
    }

    /** @return list<string> */
    private static function single(?string $value): array
    {
        return $value === null ? [] : [$value];
    }

    // Static factory method
    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $metadata = new self();

        // Tag mappings to properties
        $tagMappings = [
            'title' => ['title', 'Title', 'TITLE', 'TIT2'],
            'album' => ['album', 'Album', 'ALBUM', 'TALB'],
            'artist' => ['artist', 'Artist', 'ARTIST', 'TPE1'],
            'albumArtist' => ['albumartist', 'AlbumArtist', 'ALBUMARTIST', 'TPE2'],
            'trackNumber' => ['tracknumber', 'TrackNumber', 'TRACKNUMBER', 'TRCK'],
            'discNumber' => ['discnumber', 'DiscNumber', 'DISCNUMBER'],
            'year' => ['year', 'Year', 'YEAR', 'TDRC'],
            'genre' => ['genre', 'Genre', 'GENRE', 'TCON'],
            'comment' => ['comment', 'Comment', 'COMMENT', 'COMM'],
            'composer' => ['composer', 'Composer', 'COMPOSER', 'TCOM'],
            'bpm' => ['bpm', 'BPM', 'TBPM'],
            'duration' => ['duration', 'Duration', 'DURATION'],
            'bitrate' => ['bitrate', 'Bitrate', 'BITRATE'],
            'sampleRate' => ['samplerate', 'SampleRate', 'SAMPLERATE'],
            'channels' => ['channels', 'Channels', 'CHANNELS'],
            'mbid' => ['mbid', 'MBID'],
            'mbAlbumId' => ['mbalbumid', 'MbAlbumId', 'MBALBUMID'],
            'mbArtistId' => ['mbartistid', 'MbArtistId', 'MBARTISTID'],
            'coverArt' => ['coverart', 'CoverArt', 'COVERART'],
        ];

        foreach ($tagMappings as $property => $tags) {
            if (!isset($data[$property])) {
                continue;
            }

            $value = $data[$property];

            // Handle arrays for genre and coverArt
            if (in_array($property, ['genre', 'coverArt'], true)) {
                if (is_string($value)) {
                    // Convert comma-separated string to array
                    $value = array_map('trim', explode(',', $value)) |> array_filter(...);
                } elseif (!is_array($value)) {
                    continue;
                }
            } else {
                // Ensure null for empty values
                if (is_string($value) && trim($value) === '') {
                    $value = null;
                }
            }

            // Set the property using the setter
            $setter = 'set' . ucfirst($property);
            if (method_exists($metadata, $setter)) {
                $metadata->$setter($value);
            }
        }

        return $metadata;
    }
}