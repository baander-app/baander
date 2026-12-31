<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;

/** What one FFmpeg or ffprobe input is, which decides the demuxers and protocols allowed to open it. */
enum FFmpegInputKind
{
    case LibraryAudio;
    case LibraryVideo;
    /** One DVD-Video title: `dvdvideo` reads it through libdvdread and demuxes its program stream with a nested `mpeg`. */
    case DvdTitle;
    /** One Blu-ray playlist: the `bluray` protocol presents its clips as one transport stream for `mpegts`. */
    case BlurayPlaylist;
    /** The DASH manifest a worker published, with its fragmented MP4 tracks. */
    case PublishedPresentation;
    /** A `lavfi` source written by the application, such as a hardware probe's test frame. */
    case GeneratedSource;
    /** A concat list of the MPEG program stream cells a DVD menu runtime captured. */
    case DiscMenuCells;
    /** A concat list of the BDAV transport stream play items a Blu-ray menu runtime captured. */
    case DiscMenuTransportCells;
    /** An MP4 a download encode wrote: one of its chunks, or the file the chunks joined into. */
    case DownloadChunk;
    /** A concat list of a download encode's chunks, which names each chunk relative to the list. */
    case DownloadChunkList;
    /** A text subtitle track a download carries, extracted to WebVTT. */
    case DownloadSubtitle;
    /** The image subtitle stream a download draws into its picture, copied from its source. */
    case DownloadSubtitleImages;
    /** The chapters a download carries, as an FFmpeg metadata file. */
    case DownloadMetadata;
    /** The poster a download carries as its cover art, one JPEG, PNG or WebP file. */
    case DownloadCover;
    /** The pictures of a timeline preview, which lie on one sheet: JPEG files numbered from 000. */
    case TimelinePreviewPictures;
    /** The picture of one page, unpacked from a comic. */
    case ComicPage;

    /** The comma-separated demuxers FFmpeg may pick, or null for a forced `lavfi` input. */
    public function formatWhitelist(): ?string
    {
        return match ($this) {
            self::LibraryAudio => implode(',', MediaContainer::demuxers(MediaKind::Audio)),
            self::LibraryVideo => implode(',', MediaContainer::demuxers(MediaKind::Video)),
            self::DvdTitle => 'dvdvideo,mpeg',
            self::BlurayPlaylist => 'mpegts',
            self::PublishedPresentation => 'dash,mov',
            self::GeneratedSource => null,
            self::DiscMenuCells => 'concat,mpeg',
            self::DiscMenuTransportCells => 'concat,mpegts',
            self::DownloadChunk => 'mov',
            self::DownloadChunkList => 'concat,mov',
            self::DownloadSubtitle => 'webvtt',
            self::DownloadSubtitleImages => 'matroska',
            self::DownloadMetadata => 'ffmetadata',
            self::DownloadCover, self::TimelinePreviewPictures => 'image2',
            self::ComicPage => 'jpeg_pipe,png_pipe,gif,webp_pipe,bmp_pipe,tiff_pipe,jpegxl_pipe,mov',
        };
    }

    /** The comma-separated input protocols FFmpeg may open for a whitelisted input. */
    public function protocolWhitelist(): string
    {
        return $this === self::BlurayPlaylist ? 'file,bluray' : 'file';
    }
}
