import { constants } from 'node:fs';
import { access, mkdir, stat } from 'node:fs/promises';
import { isAbsolute, join } from 'node:path';
import { DeviceIdentity } from './DeviceIdentity';
import { DownloadManifest } from './DownloadManifest';
import { OfflineProgressQueue } from './OfflineProgressQueue';
import { TransferEngine, isStoredFile } from './TransferEngine';
import { freeSpaceIn, isId, normalizedAccount, validId } from './paths';
import type { StoredDownloadFile } from '../../protocols/baander-media';
import type { TransferRequest } from './httpRequest';
import type {
  DownloadAccount,
  DownloadChange,
  DownloadListResult,
  DownloadManifestEntry,
  DownloadMedia,
  OfflineProgressReport,
  StartDownloadTransferRequest,
} from './types';

export interface DownloadServiceOptions {
  userDataDir: string;
  defaultFolder: string;
  request?: TransferRequest;
  freeSpace?: (folder: string) => Promise<number | null>;
  reveal?: (path: string) => void | Promise<void>;
  now?: () => Date;
  /** Waits between two attempts of a transfer; see `TransferEngineOptions`. */
  wait?: (milliseconds: number, signal: AbortSignal) => Promise<void>;
}

/** Main-process owner of desktop download identity, manifest, transfers, files and offline progress. */
export class DownloadService {
  private readonly identity: DeviceIdentity;
  private readonly manifest: DownloadManifest;
  private readonly engine: TransferEngine;
  private readonly progress: OfflineProgressQueue;
  private readonly freeSpace: (folder: string) => Promise<number | null>;
  private readonly reveal: (path: string) => void | Promise<void>;
  private readonly listeners = new Set<(change: DownloadChange) => void>();
  private readonly now: () => Date;

  constructor(options: DownloadServiceOptions) {
    this.now = options.now ?? (() => new Date());
    this.identity = new DeviceIdentity(join(options.userDataDir, 'downloads', 'device-id.json'));
    this.manifest = new DownloadManifest(join(options.userDataDir, 'downloads', 'state.json'), options.defaultFolder);
    this.freeSpace = options.freeSpace ?? freeSpaceIn;
    this.progress = new OfflineProgressQueue(this.manifest);
    this.engine = new TransferEngine(this.manifest, {
      request: options.request,
      freeSpace: options.freeSpace,
      now: this.now,
      wait: options.wait,
      onChange: (account, downloadId) => this.emit(account, downloadId),
    });
    this.reveal = options.reveal ?? (async (path: string) => {
      const { shell } = await import('electron');
      shell.showItemInFolder(path);
    });
  }

  claimDeviceId(legacyId?: unknown): string {
    return this.identity.claim(legacyId);
  }

  onChange(listener: (change: DownloadChange) => void): () => void {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  }

  accounts(): DownloadAccount[] {
    return this.manifest.accounts();
  }

  async list(accountValue: unknown): Promise<DownloadListResult> {
    const account = normalizedAccount(accountValue);
    await this.updateMissing(account);
    const entries = this.manifest.entries(account);
    const folder = await this.ensureFolder();
    let folderTotalBytes = 0;
    for (const entry of entries) {
      folderTotalBytes += entry.status === 'ready' ? entry.sizeBytes : entry.receivedBytes;
    }
    return {
      folder,
      downloads: entries,
      folderTotalBytes,
      freeBytes: await this.freeSpace(folder),
    };
  }

  async startTransfer(value: unknown): Promise<DownloadManifestEntry> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) throw new Error('Invalid download transfer');
    return this.engine.start(value as StartDownloadTransferRequest);
  }

  async pauseTransfer(account: unknown, downloadId: unknown): Promise<DownloadManifestEntry | null> {
    return this.engine.pause(normalizedAccount(account), downloadId);
  }

  async resumeTransfer(account: unknown, downloadId: unknown): Promise<DownloadManifestEntry | null> {
    return this.engine.resume(normalizedAccount(account), downloadId);
  }

  async deleteDownload(account: unknown, downloadId: unknown): Promise<boolean> {
    return this.engine.remove(normalizedAccount(account), downloadId);
  }

  async revealDownload(account: unknown, downloadId: unknown): Promise<boolean> {
    const normalized = normalizedAccount(account);
    const id = validId(downloadId, 'download');
    const entry = this.manifest.entry(normalized, id);
    if (entry === null || !(await isFile(entry.path))) return false;
    await this.reveal(entry.path);
    return true;
  }

  readTracks(account: unknown, downloadId: unknown): DownloadMedia | null {
    const normalized = normalizedAccount(account);
    const id = validId(downloadId, 'download');
    const entry = this.manifest.entry(normalized, id);
    if (entry === null) return null;
    return {
      downloadId: id,
      url: `baander-media://download/${encodeURIComponent(id)}`,
      audioTracks: entry.audioTracks,
      subtitleTracks: entry.subtitleTracks,
      chapters: entry.chapters,
      resumePosition: entry.resumePosition ?? null,
    };
  }

  /** Resolves the stored download file for the media scheme; null while no ready file exists. */
  fileFor(downloadId: string): StoredDownloadFile | undefined {
    const entry = isId(downloadId) ? this.manifest.findById(downloadId) : null;
    return entry?.status === 'ready' ? { folder: entry.folder, path: entry.path } : undefined;
  }

  getFolder(): string {
    return this.manifest.getFolder();
  }

  /** Sends later downloads to the folder; files that are already stored stay where they are. */
  async setFolder(value: unknown): Promise<string> {
    if (typeof value !== 'string' || value === '' || value.length > 4096 || value.includes('\0') || !isAbsolute(value)) {
      throw new Error('Invalid downloads folder');
    }
    await mkdir(value, { recursive: true });
    const info = await stat(value);
    if (!info.isDirectory()) throw new Error('Invalid downloads folder');
    await access(value, constants.W_OK);
    this.manifest.setFolder(value);
    return value;
  }

  enqueueProgress(account: unknown, report: unknown): OfflineProgressReport[] {
    const normalized = normalizedAccount(account);
    const pending = this.progress.enqueue(normalized, report);
    this.emit(normalized, null);
    return pending;
  }

  drainProgress(account: unknown): OfflineProgressReport[] {
    return this.progress.drain(normalizedAccount(account));
  }

  ackProgress(account: unknown, videoPublicId: unknown, reportedAt: unknown): void {
    const normalized = normalizedAccount(account);
    this.progress.ack(normalized, videoPublicId, reportedAt);
    this.emit(normalized, null);
  }

  discardProgress(account: unknown, videoPublicId: unknown, reportedAt?: unknown): void {
    const normalized = normalizedAccount(account);
    this.progress.discard(normalized, videoPublicId, reportedAt);
    this.emit(normalized, null);
  }

  waitForIdle(account: unknown, downloadId: unknown): Promise<void> {
    return this.engine.waitForIdle(normalizedAccount(account), downloadId);
  }

  /** A finished file can go away and come back with its drive. */
  private async updateMissing(account: DownloadAccount): Promise<void> {
    let changed = false;
    for (const seen of this.manifest.entries(account)) {
      if (seen.status !== 'ready' && seen.status !== 'missing') continue;
      const status = (seen.status === 'ready' ? await isFile(seen.path) : await isStoredFile(seen)) ? 'ready' : 'missing';
      // The entry can be deleted or fetched again while the file is looked up.
      const entry = this.manifest.entry(account, seen.downloadId);
      if (entry?.status !== seen.status || status === seen.status) continue;
      this.manifest.put(account, { ...entry, status, updatedAt: this.now().toISOString() }, false);
      changed = true;
    }
    if (changed) this.manifest.save();
  }

  private async ensureFolder(): Promise<string> {
    const folder = this.manifest.getFolder();
    await mkdir(folder, { recursive: true }).catch(() => undefined);
    return folder;
  }

  private emit(account: DownloadAccount, downloadId: string | null): void {
    const change: DownloadChange = {
      account,
      downloadId,
      downloads: this.manifest.entries(account),
    };
    for (const listener of this.listeners) listener(change);
  }
}

async function isFile(path: string): Promise<boolean> {
  try {
    return (await stat(path)).isFile();
  } catch {
    return false;
  }
}
