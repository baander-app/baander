<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;

/**
 * Owned audio presentations with read-only completed-artifact lookup.
 *
 * Encoded renditions may stream progressively. Copies of AAC or MP3 audio into
 * MP4, which keep the encoded audio and give each packet a place in the file's index, become
 * readable only after the worker publishes a completed MP4 file. Callers must
 * authorize access to the track before looking up or requesting a rendition.
 */
interface AudioRenditionPortInterface
{
    /**
     * Find a completed stream copy without admitting work.
     *
     * @param AudioRenditionFormat $codec what the source stream holds, AAC or MP3
     */
    public function findCompleteCopy(string $trackKey, string $sourcePath, string $sourceHash, int $streamIndex, AudioRenditionFormat $codec = AudioRenditionFormat::Aac): ?AudioRendition;

    /**
     * Copy the selected audio to a completed, Range-capable MP4 file.
     *
     * @param AudioRenditionFormat $codec what the source stream holds, AAC or MP3
     *
     * @throws AudioRenditionBusyException   when the copy is still queued or running after the whole start wait; it goes on, and a later request finds it
     * @throws AudioRenditionFailedException when the source changes, copying fails or work cannot complete
     */
    public function openCopy(string $trackKey, string $sourcePath, string $sourceHash, int $streamIndex, AudioRenditionFormat $codec = AudioRenditionFormat::Aac): AudioRendition;

    /**
     * Ask for a copy and return at once: the complete file, or null while the copy is queued or runs.
     *
     * @param AudioRenditionFormat $codec what the source stream holds, AAC or MP3
     *
     * @throws AudioRenditionFailedException when the copy failed because of the file, or for another reason within the last minute
     */
    public function prepareCopy(string $trackKey, string $sourcePath, string $sourceHash, int $streamIndex, AudioRenditionFormat $codec = AudioRenditionFormat::Aac): ?AudioRendition;

    /**
     * Ask for the conversion of a file of a book or an episode and return at once: the complete file, or null while
     * the conversion is queued or runs. A member has two unfinished conversions at most; one that is queued and that
     * nobody asks for any more makes way for another.
     *
     * @param int $bitrate  target bitrate in bits per second; it snaps down to the format's bitrate ladder
     * @param int $lengthMs the length of the audio
     *
     * @throws AudioRenditionBusyException   when the member has two unfinished conversions and none makes way
     * @throws AudioRenditionFailedException when the encode failed because of the file, or for another reason within the last minute
     */
    public function prepare(Uuid $member, string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate, int $lengthMs): ?AudioRendition;

    /**
     * Wait for a prepared encode as open() does, without asking for one.
     *
     * @return ?AudioRendition null when it was not prepared, or has left the cache since
     *
     * @throws AudioRenditionBusyException   when no audio slot has taken it after the whole start wait; it keeps its place
     * @throws AudioRenditionFailedException when the encode failed or cannot start
     */
    public function openPrepared(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): ?AudioRendition;

    /**
     * Wait for a prepared copy as openCopy() does, without asking for one.
     *
     * @param AudioRenditionFormat $codec what the source stream holds, AAC or MP3
     *
     * @return ?AudioRendition null when it was not prepared, or has left the cache since
     *
     * @throws AudioRenditionBusyException   when the copy is not finished after the whole start wait; it goes on
     * @throws AudioRenditionFailedException when copying failed
     */
    public function openPreparedCopy(string $trackKey, string $sourcePath, string $sourceHash, int $streamIndex, AudioRenditionFormat $codec = AudioRenditionFormat::Aac): ?AudioRendition;

    /** Find a complete, current artifact without admitting or repairing work. */
    public function findComplete(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): ?AudioRendition;

    /**
     * @param string $trackKey   stable identifier of the track (its public ID)
     * @param string $sourcePath absolute path of the original audio file
     * @param int    $bitrate    target bitrate in bits per second; it snaps down to the format's bitrate ladder
     *
     * @throws AudioRenditionBusyException   when a new encode is needed and every audio slot stays busy for the whole start wait; the encode stays queued
     * @throws AudioRenditionFailedException when the encode fails before any audio is produced or cannot start
     */
    public function open(string $trackKey, string $sourcePath, AudioRenditionFormat $format, int $bitrate): AudioRendition;
}
