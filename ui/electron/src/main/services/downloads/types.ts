/** A server origin and member public ID whose manifest, files and progress queue are kept apart. */
export interface DownloadAccount {
  serverOrigin: string;
  userId: string;
}

export type DownloadStatus = 'transferring' | 'paused' | 'ready' | 'missing' | 'failed';
export type DownloadPauseReason = 'user' | 'low_space' | 'interrupted' | null;

/**
 * `size_exceeded`: the server sent more than it announced. `folder_unavailable`: the downloads folder
 * cannot be written. `network_error`: the connection stayed away.
 */
export type DownloadFailure =
  | 'checksum_mismatch'
  | 'http_error'
  | 'network_error'
  | 'size_exceeded'
  | 'folder_unavailable';

export interface DownloadAudioTrack {
  language: string;
  /** The track's title; empty when only its language names it. */
  label: string;
  default: boolean;
}

export interface DownloadSubtitleTrack {
  language: string;
  label: string;
  default: boolean;
  /** The track's cues as a WebVTT document. */
  cues: string;
}

export interface DownloadChapter {
  title: string;
  /** Seconds from the start of the file. */
  start: number;
  end: number;
}

export interface DownloadTrackHint {
  kind: 'audio' | 'subtitle';
  language?: string | null;
  label?: string | null;
  default?: boolean;
}

export type DownloadTitleKind = 'movie' | 'episode' | 'extra';

export interface DownloadManifestEntry {
  downloadId: string;
  videoPublicId: string;
  titleKind?: DownloadTitleKind;
  titleId?: string;
  title: string;
  fileName: string;
  folder: string;
  path: string;
  url: string;
  extension: string;
  original: boolean;
  /** Expected SHA-256 of the transferred file, in lowercase hex. */
  sha256: string;
  status: DownloadStatus;
  pauseReason: DownloadPauseReason;
  failure: DownloadFailure | null;
  /** Total or completed file size in bytes, when known. */
  sizeBytes: number;
  receivedBytes: number;
  etag: string | null;
  audioTracks: DownloadAudioTrack[];
  subtitleTracks: DownloadSubtitleTrack[];
  chapters: DownloadChapter[];
  trackHints: DownloadTrackHint[];
  /** Seconds at which offline viewing stopped; absent when not started or watched to the end. */
  resumePosition?: number;
  createdAt: string;
  updatedAt: string;
}

export interface StartDownloadTransferRequest {
  account: DownloadAccount;
  downloadId: string;
  videoPublicId: string;
  titleKind?: DownloadTitleKind;
  titleId?: string;
  url: string;
  sha256: string;
  title: string;
  extension?: string;
  original?: boolean;
  sizeBytes?: number | null;
  tracks?: DownloadTrackHint[];
}

export interface DownloadListResult {
  folder: string;
  downloads: DownloadManifestEntry[];
  folderTotalBytes: number;
  freeBytes: number | null;
}

export interface DownloadMedia {
  downloadId: string;
  url: string;
  audioTracks: DownloadAudioTrack[];
  subtitleTracks: DownloadSubtitleTrack[];
  chapters: DownloadChapter[];
  /** Seconds at which offline viewing stopped, or null to start at the beginning. */
  resumePosition: number | null;
}

export interface DownloadChange {
  account: DownloadAccount;
  /** The download that changed or was deleted; null for the account's queued progress. */
  downloadId: string | null;
  downloads: DownloadManifestEntry[];
}

export interface OfflineProgressReport {
  videoPublicId: string;
  titleKind: DownloadTitleKind;
  titleId: string;
  positionSeconds: number;
  action: 'pause' | 'end';
  /** ISO 8601 instant when the player observed the event. */
  reportedAt: string;
}
