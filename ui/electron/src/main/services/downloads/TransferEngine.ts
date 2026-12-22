import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { mkdir, open, rename, rm, stat, statfs } from 'node:fs/promises';
import { join } from 'node:path';
import type {
  DownloadAccount,
  DownloadManifestEntry,
  DownloadTrackHint,
  StartDownloadTransferRequest,
} from './types';
import type { DownloadManifest } from './DownloadManifest';
import { Mp4TrackReader } from './Mp4TrackReader';
import { downloadExtension, chooseFileName, normalizedAccount, scopeKey, validId } from './paths';
import { electronNetRequest, type TransferHttpResponse, type TransferRequest } from './httpRequest';

interface Task {
  key: string;
  pauseReason: 'user' | 'low_space' | null;
  abort: AbortController;
  promise: Promise<void>;
}

export interface TransferEngineOptions {
  request?: TransferRequest;
  freeSpace?: (folder: string) => Promise<number | null>;
  reader?: Mp4TrackReader;
  onChange?: (account: DownloadAccount, entry: DownloadManifestEntry) => void;
  now?: () => Date;
}

const SHA256 = /^[0-9a-f]{64}$/;
const SPACE_CHECK_BYTES = 1_000_000;
const PROGRESS_SAVE_MS = 250;

/** Moves a download's bytes into its folder with Range/If-Range resume, SHA-256 verification and disk-space checks. */
export class TransferEngine {
  private readonly tasks = new Map<string, Task>();
  private readonly request: TransferRequest;
  private readonly freeSpace: (folder: string) => Promise<number | null>;
  private readonly reader: Mp4TrackReader;
  private readonly now: () => Date;

  constructor(
    private readonly manifest: DownloadManifest,
    private readonly options: TransferEngineOptions = {},
  ) {
    this.request = options.request ?? electronNetRequest;
    this.freeSpace = options.freeSpace ?? defaultFreeSpace;
    this.reader = options.reader ?? new Mp4TrackReader();
    this.now = options.now ?? (() => new Date());
  }

  async start(value: StartDownloadTransferRequest): Promise<DownloadManifestEntry> {
    const request = this.validateStart(value);
    const account = request.account;
    const key = taskKey(account, request.downloadId);
    const active = this.tasks.get(key);
    if (active !== undefined) return this.requiredEntry(account, request.downloadId);

    let entry = this.manifest.entry(account, request.downloadId);
    if (entry !== null && entry.status === 'ready') return entry;
    if (entry !== null && entry.status === 'missing') {
      this.manifest.remove(account, request.downloadId);
      entry = null;
    }

    if (entry === null) {
      const folder = this.manifest.getFolder();
      await mkdir(folder, { recursive: true });
      const used = new Set(this.manifest.allEntries().map(({ entry: existing }) => existing.path));
      const fileName = chooseFileName(folder, request.title, request.extension, used);
      const path = join(folder, fileName);
      const timestamp = this.now().toISOString();
      entry = {
        downloadId: request.downloadId,
        videoPublicId: request.videoPublicId,
        ...(request.titleKind === undefined ? {} : { titleKind: request.titleKind, titleId: request.titleId }),
        title: request.title,
        fileName,
        folder,
        path,
        url: request.url,
        extension: request.extension,
        original: request.original,
        sha256: request.sha256,
        status: 'transferring',
        pauseReason: null,
        failure: null,
        sizeBytes: request.sizeBytes ?? 0,
        receivedBytes: 0,
        etag: null,
        audioTracks: [],
        subtitleTracks: [],
        chapters: [],
        trackHints: request.tracks,
        createdAt: timestamp,
        updatedAt: timestamp,
      };
    } else {
      entry = {
        ...entry,
        videoPublicId: request.videoPublicId,
        ...(request.titleKind === undefined ? {} : { titleKind: request.titleKind, titleId: request.titleId }),
        title: request.title,
        url: request.url,
        sha256: request.sha256,
        trackHints: request.tracks,
        status: 'transferring',
        pauseReason: null,
        failure: null,
        updatedAt: this.now().toISOString(),
      };
    }
    this.manifest.put(account, entry, true);
    this.notify(account, entry);
    this.launch(account, entry.downloadId);
    return this.requiredEntry(account, entry.downloadId);
  }

  async resume(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<DownloadManifestEntry | null> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    const key = taskKey(account, downloadId);
    if (this.tasks.has(key)) return this.requiredEntry(account, downloadId);
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null) return null;
    if (entry.status === 'ready') return entry;
    const resumed: DownloadManifestEntry = {
      ...entry,
      status: 'transferring',
      pauseReason: null,
      failure: null,
      updatedAt: this.now().toISOString(),
    };
    this.manifest.put(account, resumed, true);
    this.notify(account, resumed);
    this.launch(account, downloadId);
    return this.requiredEntry(account, downloadId);
  }

  async pause(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<DownloadManifestEntry | null> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    const key = taskKey(account, downloadId);
    const task = this.tasks.get(key);
    if (task !== undefined) {
      task.pauseReason ??= 'user';
      task.abort.abort();
      await task.promise;
    }
    return this.manifest.entry(account, downloadId);
  }

  async remove(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<boolean> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    const key = taskKey(account, downloadId);
    const task = this.tasks.get(key);
    if (task !== undefined) {
      task.abort.abort();
      await task.promise;
    }
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null) return false;
    await rm(entry.path, { force: true }).catch(() => undefined);
    await rm(`${entry.path}.part`, { force: true }).catch(() => undefined);
    this.manifest.remove(account, downloadId);
    this.notify(account, null);
    return true;
  }

  /** Waits for the transfer task currently running for a download, if any. */
  async waitForIdle(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<void> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    await this.tasks.get(taskKey(account, downloadId))?.promise;
  }

  private launch(account: DownloadAccount, downloadId: string): void {
    const key = taskKey(account, downloadId);
    if (this.tasks.has(key)) return;
    const task: Task = {
      key,
      pauseReason: null,
      abort: new AbortController(),
      promise: Promise.resolve(),
    };
    task.promise = this.run(account, downloadId, task)
      .catch((error: unknown) => this.failTransfer(account, downloadId, error))
      .finally(() => {
        if (this.tasks.get(key) === task) this.tasks.delete(key);
      });
    this.tasks.set(key, task);
  }

  private async run(account: DownloadAccount, downloadId: string, task: Task): Promise<void> {
    const initial = this.manifest.entry(account, downloadId);
    if (initial === null) return;
    const url = new URL(initial.url);
    const partPath = `${initial.path}.part`;
    let retriedRange = false;

    for (;;) {
      let entry = this.manifest.entry(account, downloadId);
      if (entry === null) return;
      if (entry.failure === 'checksum_mismatch') {
        await rm(partPath, { force: true }).catch(() => undefined);
        entry = { ...entry, failure: null, etag: null, receivedBytes: 0, status: 'transferring', pauseReason: null };
      }
      entry.updatedAt = this.now().toISOString();
      entry.status = 'transferring';
      entry.pauseReason = null;
      let existing = await fileSize(partPath);
      entry.receivedBytes = existing;
      if (entry.sizeBytes > 0) entry.sizeBytes = Math.max(entry.sizeBytes, existing);
      this.manifest.put(account, entry, true);
      this.notify(account, entry);

      if (await this.spaceShort(entry, existing)) {
        await this.finishPaused(account, entry, 'low_space');
        return;
      }

      const headers: Record<string, string> = {};
      if (existing > 0) {
        headers.Range = `bytes=${existing}-`;
        if (entry.etag !== null) headers['If-Range'] = entry.etag;
      }
      let response: TransferHttpResponse;
      try {
        response = await this.request(url.href, { method: 'GET', headers, signal: task.abort.signal });
      } catch (error) {
        if (task.pauseReason !== null || task.abort.signal.aborted) {
          await this.finishPaused(account, entry, task.pauseReason ?? 'user');
          return;
        }
        throw error;
      }
      if (task.pauseReason !== null || task.abort.signal.aborted) {
        await drainResponse(response);
        await this.finishPaused(account, entry, task.pauseReason ?? 'user');
        return;
      }
      if (response.status === 416 && existing > 0 && !retriedRange) {
        await rm(partPath, { force: true }).catch(() => undefined);
        await drainResponse(response);
        retriedRange = true;
        continue;
      }
      if (response.status !== 200 && response.status !== 206) {
        await drainResponse(response);
        throw new Error(`HTTP ${response.status}`);
      }

      let start = 0;
      let total: number | null = entry.sizeBytes > 0 ? entry.sizeBytes : null;
      if (response.status === 206) {
        const match = response.headers.contentRange === null
          ? null
          : /^bytes (\d+)-(\d+)\/(\d+|\*)$/.exec(response.headers.contentRange.trim());
        if (match === null || Number(match[1]) !== existing) {
          await drainResponse(response);
          throw new Error('Invalid range response');
        }
        start = existing;
        if (match[3] !== '*') total = Number(match[3]);
        if (entry.etag === null && response.headers.etag !== null) entry.etag = response.headers.etag;
      } else {
        existing = 0;
        start = 0;
        const length = response.headers.contentLength;
        total = length !== null && /^\d+$/.test(length.trim()) ? Number(length) : null;
        entry.etag = response.headers.etag;
      }
      if (total !== null) entry.sizeBytes = total;
      entry.receivedBytes = start;
      entry.updatedAt = this.now().toISOString();
      this.manifest.put(account, entry, true);
      this.notify(account, entry);

      if (await this.spaceShort(entry, start)) {
        await drainResponse(response);
        await this.finishPaused(account, entry, 'low_space');
        return;
      }

      let position = start;
      const handle = await open(partPath, response.status === 200 ? 'w' : 'r+');
      let lastSave = Date.now();
      try {
        let bytesSinceSpaceCheck = 0;
        try {
          for await (const chunk of response.body) {
            if (task.pauseReason !== null || task.abort.signal.aborted) {
              task.abort.abort();
              break;
            }
            if (chunk.length === 0) continue;
            if (bytesSinceSpaceCheck >= SPACE_CHECK_BYTES && await this.spaceShort(entry, position, chunk.length)) {
              task.pauseReason = 'low_space';
              task.abort.abort();
              break;
            }
            let written = 0;
            while (written < chunk.length) {
              const result = await handle.write(chunk, written, chunk.length - written, position + written);
              if (result.bytesWritten <= 0) throw new Error('Could not write the download');
              written += result.bytesWritten;
            }
            position += chunk.length;
            bytesSinceSpaceCheck += chunk.length;
            entry.receivedBytes = position;
            if (total !== null) entry.sizeBytes = total;
            else entry.sizeBytes = Math.max(entry.sizeBytes, position);
            entry.updatedAt = this.now().toISOString();
            this.manifest.put(account, entry, false);
            if (Date.now() - lastSave >= PROGRESS_SAVE_MS) {
              this.manifest.save();
              this.notify(account, entry);
              lastSave = Date.now();
            }
          }
        } catch (error) {
          if (task.pauseReason === null && !task.abort.signal.aborted) throw error;
        }
      } finally {
        await handle.close();
      }

      if (task.pauseReason !== null || task.abort.signal.aborted) {
        await this.finishPaused(account, entry, task.pauseReason ?? 'user');
        return;
      }
      if (total !== null && position < total) {
        this.manifest.put(account, entry, true);
        this.notify(account, entry);
        continue;
      }
      if (total !== null && position > total) throw new Error('The download exceeded its expected size');

      entry.receivedBytes = position;
      entry.sizeBytes = total ?? position;
      entry.updatedAt = this.now().toISOString();
      await this.complete(account, entry, partPath);
      return;
    }
  }

  private async complete(account: DownloadAccount, entry: DownloadManifestEntry, partPath: string): Promise<void> {
    const actual = await hashFile(partPath);
    if (actual !== entry.sha256.toLowerCase()) {
      entry.status = 'failed';
      entry.failure = 'checksum_mismatch';
      entry.pauseReason = null;
      entry.receivedBytes = await fileSize(partPath);
      entry.updatedAt = this.now().toISOString();
      this.manifest.put(account, entry, true);
      this.notify(account, entry);
      return;
    }
    await rename(partPath, entry.path);
    const size = (await stat(entry.path)).size;
    entry.receivedBytes = size;
    entry.sizeBytes = size;
    try {
      const tracks = await this.reader.read(entry.path, entry.trackHints);
      entry.audioTracks = tracks.audioTracks;
      entry.subtitleTracks = tracks.subtitleTracks;
      entry.chapters = tracks.chapters;
    } catch {
      entry.audioTracks = fallbackAudioTracks(entry.trackHints);
      entry.subtitleTracks = fallbackSubtitleTracks(entry.trackHints);
      entry.chapters = [];
    }
    entry.status = 'ready';
    entry.pauseReason = null;
    entry.failure = null;
    entry.updatedAt = this.now().toISOString();
    this.manifest.put(account, entry, true);
    this.notify(account, entry);
  }

  private async finishPaused(account: DownloadAccount, entry: DownloadManifestEntry, reason: 'user' | 'low_space' | 'interrupted'): Promise<void> {
    const part = await fileSize(`${entry.path}.part`);
    entry.receivedBytes = part;
    entry.status = 'paused';
    entry.pauseReason = reason;
    entry.updatedAt = this.now().toISOString();
    this.manifest.put(account, entry, true);
    this.notify(account, entry);
  }

  private async spaceShort(entry: DownloadManifestEntry, position: number, extra = 0): Promise<boolean> {
    const needed = entry.sizeBytes > 0 ? Math.max(0, entry.sizeBytes - position) : extra;
    if (needed <= 0) return false;
    const free = await this.freeSpace(entry.folder);
    return free !== null && free < needed;
  }

  private failTransfer(account: DownloadAccount, downloadId: string, error: unknown): void {
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null || entry.status === 'ready') return;
    const message = error instanceof Error ? error.message : String(error);
    entry.status = 'failed';
    entry.pauseReason = null;
    entry.failure = /^HTTP \d+/.test(message) ? 'http_error' : 'network_error';
    entry.updatedAt = this.now().toISOString();
    this.manifest.put(account, entry, true);
    this.notify(account, entry);
  }

  private notify(account: DownloadAccount, entry: DownloadManifestEntry | null): void {
    if (entry !== null) this.options.onChange?.(account, entry);
  }

  private requiredEntry(account: DownloadAccount, downloadId: string): DownloadManifestEntry {
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null) throw new Error('Download not found');
    return entry;
  }

  private validateStart(value: StartDownloadTransferRequest): ValidatedStart {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) throw new Error('Invalid download transfer');
    const raw = value as unknown as Record<string, unknown>;
    const account = normalizedAccount(raw.account);
    const downloadId = validId(raw.downloadId, 'download');
    const videoPublicId = validId(raw.videoPublicId, 'video');
    const title = typeof raw.title === 'string' && raw.title.trim() !== '' && raw.title.length <= 1000
      ? raw.title
      : (() => { throw new Error('Invalid download title'); })();
    if (typeof raw.url !== 'string' || raw.url === '') throw new Error('Invalid download URL');
    let url: URL;
    try {
      url = new URL(raw.url, account.serverOrigin);
    } catch {
      throw new Error('Invalid download URL');
    }
    if ((url.protocol !== 'https:' && url.protocol !== 'http:') || url.origin !== account.serverOrigin
      || url.username !== '' || url.password !== '') {
      throw new Error('Invalid download URL');
    }
    const sha256 = typeof raw.sha256 === 'string' && SHA256.test(raw.sha256.toLowerCase())
      ? raw.sha256.toLowerCase()
      : (() => { throw new Error('Invalid download SHA-256'); })();
    const original = raw.original === true;
    const extension = downloadExtension(raw.extension, original);
    const sizeBytes = raw.sizeBytes === undefined || raw.sizeBytes === null
      ? null
      : typeof raw.sizeBytes === 'number' && Number.isSafeInteger(raw.sizeBytes) && raw.sizeBytes >= 0
        ? raw.sizeBytes
        : (() => { throw new Error('Invalid download size'); })();
    const tracks = raw.tracks === undefined ? [] : normalizeTrackHints(raw.tracks);
    const titleKind = raw.titleKind === undefined ? undefined : normalizeTitleKind(raw.titleKind);
    const titleId = titleKind === undefined ? undefined : validId(raw.titleId, 'download title');
    return {
      account,
      downloadId,
      videoPublicId,
      ...(titleKind === undefined ? {} : { titleKind, titleId }),
      title,
      url: url.href,
      sha256,
      original,
      extension,
      sizeBytes,
      tracks,
    };
  }
}

interface ValidatedStart {
  account: DownloadAccount;
  downloadId: string;
  videoPublicId: string;
  titleKind?: DownloadManifestEntry['titleKind'];
  titleId?: string;
  title: string;
  url: string;
  sha256: string;
  original: boolean;
  extension: string;
  sizeBytes: number | null;
  tracks: DownloadTrackHint[];
}

function normalizeTitleKind(value: unknown): DownloadManifestEntry['titleKind'] {
  if (value === 'movie' || value === 'episode' || value === 'extra') return value;
  throw new Error('Invalid download title kind');
}

function normalizeTrackHints(value: unknown): DownloadTrackHint[] {
  if (!Array.isArray(value) || value.length > 64) throw new Error('Invalid download tracks');
  return value.map((item) => {
    if (typeof item !== 'object' || item === null || Array.isArray(item)) throw new Error('Invalid download track');
    const raw = item as Record<string, unknown>;
    if (raw.kind !== 'audio' && raw.kind !== 'subtitle') throw new Error('Invalid download track');
    const language = raw.language === null || raw.language === undefined
      ? null
      : typeof raw.language === 'string' && raw.language.length <= 32
        ? raw.language
        : (() => { throw new Error('Invalid download track'); })();
    const label = raw.label === null || raw.label === undefined
      ? null
      : typeof raw.label === 'string' && raw.label.length <= 200
        ? raw.label
        : (() => { throw new Error('Invalid download track'); })();
    if (raw.default !== undefined && typeof raw.default !== 'boolean') throw new Error('Invalid download track');
    return { kind: raw.kind, language, label, default: raw.default as boolean | undefined };
  });
}

function fallbackAudioTracks(hints: readonly DownloadTrackHint[]) {
  return hints.filter((hint) => hint.kind === 'audio').map((hint, index) => ({
    language: hint.language ?? 'und',
    label: hint.label ?? `Audio ${index + 1}`,
    default: hint.default ?? index === 0,
  }));
}

function fallbackSubtitleTracks(hints: readonly DownloadTrackHint[]) {
  return hints.filter((hint) => hint.kind === 'subtitle').map((hint, index) => ({
    language: hint.language ?? 'und',
    label: hint.label ?? `Subtitles ${index + 1}`,
    default: hint.default ?? index === 0,
    cues: 'WEBVTT\n\n',
  }));
}

async function fileSize(path: string): Promise<number> {
  try {
    return (await stat(path)).size;
  } catch {
    return 0;
  }
}

async function hashFile(path: string): Promise<string> {
  const hash = createHash('sha256');
  await new Promise<void>((resolve, reject) => {
    createReadStream(path)
      .on('data', (chunk) => hash.update(chunk))
      .on('end', () => resolve())
      .on('error', reject);
  });
  return hash.digest('hex');
}

async function defaultFreeSpace(folder: string): Promise<number | null> {
  try {
    const stats = await statfs(folder);
    return Number(stats.bavail) * Number(stats.bsize);
  } catch {
    return null;
  }
}

async function drainResponse(response: TransferHttpResponse): Promise<void> {
  const iterator = response.body[Symbol.asyncIterator]();
  try {
    await iterator.return?.();
  } catch {
    // The response is already being abandoned; nothing else to release.
  }
}

function taskKey(account: DownloadAccount, downloadId: string): string {
  return `${scopeKey(account)}|${downloadId}`;
}
