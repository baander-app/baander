import { ipcRenderer } from 'electron';
import type {
  DownloadAccount,
  DownloadChange,
  DownloadListResult,
  DownloadManifestEntry,
  DownloadMedia,
  OfflineProgressReport,
  StartDownloadTransferRequest,
} from '../../main/services/downloads/types';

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

  /** Opens the system's folder dialog; answers the new downloads folder, or null when the member cancels. */
  chooseFolder: (): Promise<string | null> => ipcRenderer.invoke('baander:downloads:choose-folder'),

  onChanged: (callback: (change: DownloadChange) => void) => {
    const listener = (_event: unknown, change: DownloadChange) => callback(change);
    ipcRenderer.on('baander:downloads:changed', listener);

    return () => ipcRenderer.removeListener('baander:downloads:changed', listener);
  },
} as const;

export type DownloadBridge = typeof downloadsBridge;
