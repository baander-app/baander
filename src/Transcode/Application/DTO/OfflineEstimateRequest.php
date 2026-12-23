<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** One quality-level selection of a download to measure by sample encodes, and where its samples go. */
final readonly class OfflineEstimateRequest
{
    /**
     * @param string $sourceHash the source's content hash the selection was made for; another one fails the estimate
     * @param int $sourceSize the source file's size then, in bytes; a disc title's backup is not compared
     * @param int $sourceModifiedAt the source file's modification time then, in epoch seconds
     * @param string $resolution a quality ladder tier name, or the source's own size as a requested quality names it
     * @param string $videoCodec `h264`, `hevc`, `av1` or `vvc`
     * @param int $level the quality level's number
     * @param list<int> $audioStreams the source's audio stream indexes the file carries
     * @param list<int> $copiedAudioStreams those of the audio streams the device plays as they are, which are copied
     * @param ?string $pinnedEncoder the encoder the download pinned, if any
     * @param string $workDirectory where the samples and their records stay between runs
     * @param int $threads the threads each encode command takes
     */
    public function __construct(
        public Uuid $videoId,
        public string $sourceHash,
        public int $sourceSize,
        public int $sourceModifiedAt,
        public string $resolution,
        public string $videoCodec,
        public int $level,
        public array $audioStreams,
        public array $copiedAudioStreams,
        public bool $keepHdr,
        public ?string $pinnedEncoder,
        public VmafModel $model,
        public string $workDirectory,
        public int $threads,
    ) {
    }
}
