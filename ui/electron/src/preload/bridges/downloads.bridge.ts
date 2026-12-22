import { ipcRenderer } from 'electron';

export interface DownloadAccount {
  serverOrigin: string;
  userId: string;
}

export type DownloadStatus = 'transferring' | 'paused' | 'ready' | 'missing' | 'failed';
export type DownloadPauseReason = 'user' | 'low_space' | 'interrupted' | null;

export interface DownloadAudioTrack {
  language: string;
  label: string;
  default: boolean;
}

export interface DownloadSubtitleTrack {
  language: string;
  label: string;
  default: boolean;
  /** WebVTT cues read from the prepared file's subtitle track. */
  cues: string;
}

export interface DownloadChapter {
  title: string;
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
  sha256: string;
  status: DownloadStatus;
  pauseReason: DownloadPauseReason;
  failure: string | null;
  sizeBytes: number;
  receivedBytes: number;
  etag: string | null;
  audioTracks: DownloadAudioTrack[];
  subtitleTracks: DownloadSubtitleTrack[];
  chapters: DownloadChapter[];
  trackHints: DownloadTrackHint[];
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
}

export interface DownloadChange {
  account: DownloadAccount;
  downloadId: string | null;
  downloads: DownloadManifestEntry[];
}

export interface OfflineProgressReport {
  videoPublicId: string;
  titleKind: 'movie' | 'episode' | 'extra';
  titleId: string;
  positionSeconds: number;
  action: 'pause' | 'end';
  reportedAt: string;
}

type SyncReply = { ok: true; value: string } | { ok: false; error: string };

/** Device identity, local download files, transfers and offline progress owned by the main process. */
export const downloadsBridge = {
  /** Returns the device id stored in userData, adopting the renderer's legacy id the first time. */
  claimDeviceId: (legacyId?: string): string => {
    const reply = ipcRenderer.sendSync('baander:downloads:claim-device-id', legacyId) as SyncReply;
    if (!reply?.ok) throw new Error(reply?.error ?? 'Device identity unavailable');
    return reply.value;
  },

  accounts: (): Promise<DownloadAccount[]> =>
    ipcRenderer.invoke('baander:downloads:accounts'),

  list: (account: DownloadAccount): Promise<DownloadListResult> =>
    ipcRenderer.invoke('baander:downloads:list', account),

  startTransfer: (request: StartDownloadTransferRequest): Promise<DownloadManifestEntry> =>
    ipcRenderer.invoke('baander:downloads:start', request),

  pauseTransfer: (account: DownloadAccount, downloadId: string): Promise<DownloadManifestEntry | null> =>
    ipcRenderer.invoke('baander:downloads:pause', account, downloadId),

  resumeTransfer: (account: DownloadAccount, downloadId: string): Promise<DownloadManifestEntry | null> =>
    ipcRenderer.invoke('baander:downloads:resume', account, downloadId),

  deleteDownload: (account: DownloadAccount, downloadId: string): Promise<boolean> =>
    ipcRenderer.invoke('baander:downloads:delete', account, downloadId),

  revealDownload: (account: DownloadAccount, downloadId: string): Promise<boolean> =>
    ipcRenderer.invoke('baander:downloads:reveal', account, downloadId),

  readTracks: (account: DownloadAccount, downloadId: string): Promise<DownloadMedia | null> =>
    ipcRenderer.invoke('baander:downloads:read-tracks', account, downloadId),

  enqueueProgress: (account: DownloadAccount, report: OfflineProgressReport): Promise<OfflineProgressReport[]> =>
    ipcRenderer.invoke('baander:downloads:progress-enqueue', account, report),

  drainProgress: (account: DownloadAccount): Promise<OfflineProgressReport[]> =>
    ipcRenderer.invoke('baander:downloads:progress-drain', account),

  ackProgress: (account: DownloadAccount, videoPublicId: string, reportedAt: string): Promise<boolean> =>
    ipcRenderer.invoke('baander:downloads:progress-ack', account, videoPublicId, reportedAt),

  discardProgress: (account: DownloadAccount, videoPublicId: string, reportedAt?: string): Promise<boolean> =>
    ipcRenderer.invoke('baander:downloads:progress-discard', account, videoPublicId, reportedAt),

  getFolder: (): Promise<string> => ipcRenderer.invoke('baander:downloads:get-folder'),

  setFolder: (folder: string): Promise<string> => ipcRenderer.invoke('baander:downloads:set-folder', folder),

  onChanged: (callback: (change: DownloadChange) => void) => {
    const listener = (_event: unknown, change: DownloadChange) => callback(change);
    ipcRenderer.on('baander:downloads:changed', listener);

    return () => ipcRenderer.removeListener('baander:downloads:changed', listener);
  },
} as const;

export type DownloadBridge = typeof downloadsBridge;
