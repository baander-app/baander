<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Reader;

use Baander\MediaMetadata\Model\CoverArt;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Baander\MediaMetadata\Parser\FlacParser;
use Baander\MediaMetadata\Parser\SpokenAudioTags;
use Baander\MediaMetadata\Parser\VorbisCommentFields;
use Psr\Log\LoggerInterface;

/**
 * Reads FLAC metadata by parsing the binary file directly.
 *
 * Uses FlacParser for native STREAMINFO, VORBIS_COMMENT, and
 * METADATA_BLOCK_PICTURE extraction. No external commands required.
 */
final class FlacReader
{
    use VorbisCommentFields;

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function read(string $path): ExtractedMetadata
    {
        if (!is_file($path) || !is_readable($path)) {
            $this->logger->warning('FLAC file does not exist or is not readable', ['path' => $path]);

            return new ExtractedMetadata();
        }

        try {
            $parser = new FlacParser($path, $this->logger);
            $parser->parse();
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to parse FLAC file', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            return new ExtractedMetadata();
        }

        return $this->mapToMetadata($parser);
    }

    private function mapToMetadata(FlacParser $parser): ExtractedMetadata
    {
        $metadata = new ExtractedMetadata();

        // Stream info
        $streamInfo = $parser->getStreamInfo();
        if ($streamInfo !== null) {
            $metadata->setSampleRate($streamInfo['sampleRate']);
            $metadata->setChannels($streamInfo['channels']);

            // Calculate duration from total samples / sample rate
            if ($streamInfo['totalSamples'] > 0 && $streamInfo['sampleRate'] > 0) {
                $metadata->setDuration(
                    (float) ($streamInfo['totalSamples'] / $streamInfo['sampleRate']),
                );
            }
        }

        // Vorbis comments
        $commentBlock = $parser->getVorbisCommentBlock();

        if ($commentBlock !== null) {
            $comments = $commentBlock['comments'];

            $metadata->setTitle($this->first($comments, 'TITLE'));
            $metadata->setAlbum($this->first($comments, 'ALBUM'));
            $metadata->setArtists($this->values($comments, 'ARTIST'));
            $metadata->setIndividualArtists($this->values($comments, 'ARTISTS'));
            $metadata->setAlbumArtists($this->values($comments, 'ALBUMARTIST'));
            $metadata->setComposer($this->first($comments, 'COMPOSER'));
            $metadata->setComment($this->first($comments, 'DESCRIPTION') ?? $this->first($comments, 'COMMENT'));

            $genre = $this->first($comments, 'GENRE');
            if ($genre !== null) {
                array_map('trim', explode(',', $genre)) |> $metadata->setGenre(...);
            }

            $track = $this->first($comments, 'TRACKNUMBER');
            if ($track !== null) {
                $parsed = (int) preg_replace('/[^0-9].*/', '', $track);
                if ($parsed > 0) {
                    $metadata->setTrackNumber($parsed);
                }
            }

            $disc = $this->first($comments, 'DISCNUMBER');
            if ($disc !== null) {
                $parsed = (int) preg_replace('/[^0-9].*/', '', $disc);
                if ($parsed > 0) {
                    $metadata->setDiscNumber($parsed);
                }
            }

            $date = $this->first($comments, 'DATE') ?? $this->first($comments, 'YEAR');
            if ($date !== null) {
                $parsed = (int) substr($date, 0, 4);
                if ($parsed > 0) {
                    $metadata->setYear($parsed);
                }
            }

            $bpm = $this->first($comments, 'BPM');
            if ($bpm !== null) {
                $parsed = (int) $bpm;
                if ($parsed > 0) {
                    $metadata->setBpm($parsed);
                }
            }

            // Only set duration from VORBIS comment if not already set from STREAMINFO
            if ($metadata->getDuration() === null) {
                $duration = $this->first($comments, 'DURATION');
                if ($duration !== null) {
                    $parsed = (float) $duration;
                    if ($parsed > 0) {
                        $metadata->setDuration($parsed);
                    }
                }
            }

            $metadata->setMbid($this->first($comments, 'MUSICBRAINZ_TRACKID'));
            $metadata->setMbAlbumId($this->first($comments, 'MUSICBRAINZ_ALBUMID'));
            $metadata->setMbArtistIds($this->values($comments, 'MUSICBRAINZ_ARTISTID'));
            $metadata->setMbAlbumArtistIds($this->values($comments, 'MUSICBRAINZ_ALBUMARTISTID'));
            $metadata->setBarcode($this->first($comments, 'BARCODE'));
            $metadata->setCatalogNumbers($this->values($comments, 'CATALOGNUMBER'));
            SpokenAudioTags::fill($metadata, fn (string $name): array => $this->values($comments, $name));
            $metadata->setChapters($this->chapters($comments));
        }

        // Pictures
        $pictures = [];
        foreach ($parser->getPictureBlocks() as $pictureData) {
            if ($pictureData !== []) {
                $pictures[] = CoverArt::fromArray($pictureData);
            }
        }
        $metadata->setPictures($pictures);

        return $metadata;
    }
}
