<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** One download's encode as its member chose it, and where its work and its file go. */
final readonly class OfflineEncodeRequest
{
    /**
     * @param string $sourceHash the source's content hash when the download was created; another one fails the encode
     * @param int $sourceSize the source file's size then, in bytes; a disc title's backup is not compared
     * @param int $sourceModifiedAt the source file's modification time then, in epoch seconds
     * @param string $resolution a quality ladder tier name, or the source's own size as a requested quality names it
     * @param string $videoCodec `h264`, `hevc`, `av1` or `vvc`
     * @param int $rateValue the quality level's number, the average rate in bits per second or the file's size cap in bytes
     * @param list<int> $audioStreams the source's audio stream indexes, the primary track first
     * @param list<int> $copiedAudioStreams those of the audio streams the device plays as they are, which are copied
     * @param list<string> $subtitles the inventory keys of the text subtitles the file carries as tracks, the default first
     * @param ?string $burnInSubtitle the inventory key of the subtitle drawn into the picture
     * @param OfflineFileMetadata $metadata the title's tags and cover
     * @param ?string $pinnedEncoder the encoder an earlier run of the download chose, if any
     * @param string $workDirectory where the chunks, audio tracks and their records stay between runs
     * @param string $output the file the encode writes last, by rename
     * @param int $threads the threads each video command gives its decoder, its filter graph and its encoder
     */
    public function __construct(
        public Uuid $videoId,
        public string $sourceHash,
        public int $sourceSize,
        public int $sourceModifiedAt,
        public string $resolution,
        public string $videoCodec,
        public DownloadRateMode $rateMode,
        public int $rateValue,
        public array $audioStreams,
        public array $copiedAudioStreams,
        public array $subtitles,
        public ?string $burnInSubtitle,
        public bool $keepHdr,
        public ?string $pinnedEncoder,
        public string $workDirectory,
        public string $output,
        public int $threads,
        public OfflineFileMetadata $metadata = new OfflineFileMetadata(),
    ) {
    }
}
