import { dialog, type IpcMainInvokeEvent } from 'electron';
import { getTrustedWindow } from '../../main/security/renderer-trust';
import { handleTrusted, handleTrustedSync } from '../guard';
import { IPC_CHANNELS } from '../channels';
import type { DownloadService } from '../../main/services/downloads/DownloadService';

/** Registers the main-process download service as the desktop bridge's IPC surface. */
export function registerDownloadsIpc(downloads: DownloadService): void {
  handleTrustedSync(IPC_CHANNELS.DOWNLOAD_CLAIM_DEVICE_ID, (_event, legacyId) => downloads.claimDeviceId(legacyId));

  handleTrusted(IPC_CHANNELS.DOWNLOAD_ACCOUNTS, () => downloads.accounts());
  handleTrusted(IPC_CHANNELS.DOWNLOAD_LIST, (_event, account) => downloads.list(account));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_START, (_event, request) => downloads.startTransfer(request));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_PAUSE, (_event, account, downloadId) => downloads.pauseTransfer(account, downloadId));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_RESUME, (_event, account, downloadId) => downloads.resumeTransfer(account, downloadId));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_DELETE, (_event, account, downloadId) => downloads.deleteDownload(account, downloadId));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_REVEAL, (_event, account, downloadId) => downloads.revealDownload(account, downloadId));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_READ_TRACKS, (_event, account, downloadId) => downloads.readTracks(account, downloadId));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_PROGRESS_ENQUEUE, (_event, account, report) => downloads.enqueueProgress(account, report));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_PROGRESS_DRAIN, (_event, account) => downloads.drainProgress(account));
  handleTrusted(IPC_CHANNELS.DOWNLOAD_PROGRESS_ACK, (_event, account, videoPublicId, reportedAt) => {
    downloads.ackProgress(account, videoPublicId, reportedAt);
    return true;
  });
  handleTrusted(IPC_CHANNELS.DOWNLOAD_PROGRESS_DISCARD, (_event, account, videoPublicId, reportedAt) => {
    downloads.discardProgress(account, videoPublicId, reportedAt);
    return true;
  });
  handleTrusted(IPC_CHANNELS.DOWNLOAD_GET_FOLDER, () => downloads.getFolder());
  handleTrusted(IPC_CHANNELS.DOWNLOAD_CHOOSE_FOLDER, (event) => chooseFolder(event, downloads));
}

/** The member picks the folder in the system's dialog, so the page never names a path. */
async function chooseFolder(event: IpcMainInvokeEvent, downloads: DownloadService): Promise<string | null> {
  const window = getTrustedWindow(event);
  if (!window) throw new Error('Unauthorized IPC sender');
  const { canceled, filePaths } = await dialog.showOpenDialog(window, {
    defaultPath: downloads.getFolder(),
    properties: ['openDirectory', 'createDirectory'],
  });
  return canceled || filePaths[0] === undefined ? null : downloads.setFolder(filePaths[0]);
}
