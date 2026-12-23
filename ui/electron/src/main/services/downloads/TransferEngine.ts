import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { mkdir, open, rename, rm, stat } from 'node:fs/promises';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { mainLog } from '../../log';
import type {
  DownloadAccount,
  DownloadFailure,
  DownloadManifestEntry,
  DownloadTitleKind,
  DownloadTrackHint,
  StartDownloadTransferRequest,
} from './types';
import type { DownloadManifest } from './DownloadManifest';
import { Mp4TrackReader, tracksFromHints } from './Mp4TrackReader';
import { chooseFileName, downloadExtension, freeSpaceIn, normalizedAccount, scopeKey, validId } from './paths';
import { electronNetRequest, type TransferHttpResponse, type TransferRequest } from './httpRequest';

interface Task {
  abort: AbortController;
  promise: Promise<void>;
}

export interface TransferEngineOptions {
  request?: TransferRequest;
  freeSpace?: (folder: string) => Promise<number | null>;
  onChange?: (account: DownloadAccount, downloadId: string) => void;
  now?: () => Date;
  /** Waits between two attempts, and returns early when the signal aborts. */
  wait?: (milliseconds: number, signal: AbortSignal) => Promise<void>;
}

const SHA256 = /^[0-9a-f]{64}$/;
const SPACE_CHECK_BYTES = 1_000_000;
const NOTIFY_MS = 250;
/** A restart counts the received bytes from the partial file, so progress needs no frequent save. */
const SAVE_MS = 10_000;
const RETRY_FIRST_MS = 1_000;
const RETRY_LONGEST_MS = 60_000;
/** About an hour of attempts without a new byte. They are counted, not timed, because a computer sleeps. */
const RETRY_LIMIT = 60;
const FULL_DISK = new Set(['ENOSPC', 'EDQUOT']);
const FOLDER_ERRORS = new Set(['EACCES', 'EPERM', 'EROFS', 'ENOENT', 'ENOTDIR', 'EISDIR', 'EIO', 'ENODEV']);

class TransferError extends Error {
  constructor(message: string, readonly failure: DownloadFailure, readonly retryable = false) {
    super(message);
  }
}

class LowSpaceError extends Error {}

/** Moves a download's bytes into its folder with Range/If-Range resume, SHA-256 verification and disk-space checks. */
export class TransferEngine {
  private readonly tasks = new Map<string, Task>();
  private readonly starting = new Map<string, Promise<DownloadManifestEntry>>();
  private readonly request: TransferRequest;
  private readonly freeSpace: (folder: string) => Promise<number | null>;
  private readonly reader = new Mp4TrackReader();
  private readonly now: () => Date;
  private readonly wait: (milliseconds: number, signal: AbortSignal) => Promise<void>;

  constructor(
    private readonly manifest: DownloadManifest,
    private readonly options: TransferEngineOptions = {},
  ) {
    this.request = options.request ?? electronNetRequest;
    this.freeSpace = options.freeSpace ?? freeSpaceIn;
    this.now = options.now ?? (() => new Date());
    this.wait = options.wait ?? waitFor;
  }

  /** Starts a transfer, or continues the one the manifest knows with the request's URL. */
  async start(value: StartDownloadTransferRequest): Promise<DownloadManifestEntry> {
    const request = this.validateStart(value);
    const key = taskKey(request.account, request.downloadId);
    const pending = this.starting.get(key);
    if (pending !== undefined) return pending;
    const started = this.startOnce(request).finally(() => this.starting.delete(key));
    this.starting.set(key, started);
    return started;
  }

  private async startOnce(request: ValidatedStart): Promise<DownloadManifestEntry> {
    const { account, downloadId } = request;
    if (this.tasks.has(taskKey(account, downloadId))) return this.requiredEntry(account, downloadId);

    const existing = this.manifest.entry(account, downloadId);
    if (existing?.status === 'ready') return existing;
    if (existing?.status === 'missing' && await isStoredFile(existing)) {
      existing.status = 'ready';
      this.publish(account, existing);
      return existing;
    }

    const title = request.titleKind === undefined ? {} : { titleKind: request.titleKind, titleId: request.titleId };
    const requested = {
      videoPublicId: request.videoPublicId,
      ...title,
      title: request.title,
      url: request.url,
      sha256: request.sha256,
      original: request.original,
      trackHints: request.tracks,
    };
    if (existing === null) {
      return this.launch(account, {
        ...requested,
        downloadId,
        ...this.freeFile(downloadId, request.title, request.extension),
        extension: request.extension,
        status: 'transferring',
        pauseReason: null,
        failure: null,
        sizeBytes: request.sizeBytes ?? 0,
        receivedBytes: 0,
        etag: null,
        audioTracks: [],
        subtitleTracks: [],
        chapters: [],
        createdAt: this.now().toISOString(),
        updatedAt: this.now().toISOString(),
      });
    }

    const entry = await this.prepared(existing, existing.sha256 !== request.sha256);
    return this.launch(account, { ...entry, ...requested, sizeBytes: request.sizeBytes ?? entry.sizeBytes });
  }

  async resume(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<DownloadManifestEntry | null> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null || entry.status === 'ready' || this.tasks.has(taskKey(account, downloadId))) return entry;
    return this.launch(account, await this.prepared(entry));
  }

  async pause(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<DownloadManifestEntry | null> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    await this.stop(taskKey(account, downloadId));
    return this.manifest.entry(account, downloadId);
  }

  /** Deletes the download's files, then its entry; rejects and keeps the entry when a file cannot be deleted. */
  async remove(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<boolean> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    await this.stop(taskKey(account, downloadId));
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null) return false;
    await rm(entry.path, { force: true });
    await rm(partOf(entry), { force: true });
    this.manifest.remove(account, downloadId);
    this.options.onChange?.(account, downloadId);
    return true;
  }

  async waitForIdle(accountValue: DownloadAccount, downloadIdValue: unknown): Promise<void> {
    const account = normalizedAccount(accountValue);
    const downloadId = validId(downloadIdValue, 'download');
    await this.tasks.get(taskKey(account, downloadId))?.promise;
  }

  private async stop(key: string): Promise<void> {
    await this.starting.get(key)?.catch(() => undefined);
    const task = this.tasks.get(key);
    task?.abort.abort();
    await task?.promise;
  }

  /** An unfinished entry ready for another attempt, without a partial file that cannot lead to the finished one. */
  private async prepared(entry: DownloadManifestEntry, contentChanged = false): Promise<DownloadManifestEntry> {
    const received = await fileSize(partOf(entry));
    const folderChanged = entry.folder !== this.manifest.getFolder();
    const cannotGrow = entry.failure === 'folder_unavailable' || entry.pauseReason === 'low_space';
    const move = entry.status === 'missing' || (folderChanged && (received === 0 || cannotGrow));
    if (move || contentChanged || entry.failure === 'checksum_mismatch') {
      await rm(partOf(entry), { force: true }).catch(() => undefined);
      entry = { ...entry, etag: null, receivedBytes: 0 };
    }
    return move ? { ...entry, ...this.freeFile(entry.downloadId, entry.title, entry.extension) } : entry;
  }

  /** A place in the present folder that no other download has. */
  private freeFile(downloadId: string, title: string, extension: string): Pick<DownloadManifestEntry, 'fileName' | 'folder' | 'path'> {
    const folder = this.manifest.getFolder();
    const others = this.manifest.allEntries().filter(({ entry }) => entry.downloadId !== downloadId);
    const used = new Set(others.map(({ entry }) => entry.path));
    const fileName = chooseFileName(folder, title, extension, used);
    return { folder, fileName, path: join(folder, fileName) };
  }

  private launch(account: DownloadAccount, entry: DownloadManifestEntry): DownloadManifestEntry {
    this.publish(account, { ...entry, status: 'transferring', pauseReason: null, failure: null });
    const key = taskKey(account, entry.downloadId);
    if (!this.tasks.has(key)) {
      const task: Task = { abort: new AbortController(), promise: Promise.resolve() };
      this.tasks.set(key, task);
      task.promise = this.run(account, entry.downloadId, task.abort.signal).finally(() => this.tasks.delete(key));
    }
    return this.requiredEntry(account, entry.downloadId);
  }

  /** Repeats the transfer while the connection fails, and settles the entry when it ends without the file. */
  private async run(account: DownloadAccount, downloadId: string, signal: AbortSignal): Promise<void> {
    let furthest = 0;
    let failedAttempts = 0;
    const onReceived = (position: number) => {
      if (position <= furthest) return;
      furthest = position;
      failedAttempts = 0;
    };
    for (;;) {
      try {
        await this.attempt(account, downloadId, signal, onReceived);
        return;
      } catch (error) {
        if (signal.aborted) return this.settle(account, downloadId, { status: 'paused', pauseReason: 'user' });
        if (error instanceof LowSpaceError || FULL_DISK.has(errorCode(error))) {
          return this.settle(account, downloadId, { status: 'paused', pauseReason: 'low_space' });
        }
        const { failure, retryable } = failureOf(error);
        if (!retryable || failedAttempts === RETRY_LIMIT) {
          mainLog.error('A download transfer failed', { downloadId, error });
          return this.settle(account, downloadId, { status: 'failed', failure });
        }
        await this.wait(Math.min(RETRY_LONGEST_MS, RETRY_FIRST_MS * 2 ** failedAttempts), signal);
        failedAttempts += 1;
        if (signal.aborted) return this.settle(account, downloadId, { status: 'paused', pauseReason: 'user' });
      }
    }
  }

  /** One request for the bytes that are missing, and the verification once all are there. */
  private async attempt(
    account: DownloadAccount,
    downloadId: string,
    signal: AbortSignal,
    onReceived: (position: number) => void,
  ): Promise<void> {
    signal.throwIfAborted();
    const entry = this.requiredEntry(account, downloadId);
    await mkdir(entry.folder, { recursive: true });
    const existing = await fileSize(partOf(entry));
    entry.receivedBytes = existing;
    this.publish(account, entry);
    if (existing > 0 && existing === entry.sizeBytes) return this.complete(account, entry, signal);
    await this.requireSpace(entry, existing);

    const connection = new AbortController();
    try {
      const response = await this.request(entry.url, {
        method: 'GET',
        headers: rangeHeaders(existing, entry.etag),
        signal: AbortSignal.any([signal, connection.signal]),
      });
      signal.throwIfAborted();
      if (response.status === 416 && existing > 0) {
        await rm(partOf(entry), { force: true });
        throw new TransferError('The partial file does not fit the server’s file', 'http_error', true);
      }
      const { start, total } = responseRange(response, existing);
      if (start === 0 || entry.etag === null) entry.etag = response.headers.etag;
      if (total !== null) entry.sizeBytes = total;
      entry.receivedBytes = start;
      this.publish(account, entry);
      await this.requireSpace(entry, start);
      const received = await this.receive(account, entry, response, start, signal, onReceived);
      if (total !== null && received < total) throw new TransferError('The connection ended early', 'network_error', true);
    } finally {
      connection.abort();
    }
    await this.complete(account, entry, signal);
  }

  /** Writes the body to the partial file from `start` on and returns the position it reached. */
  private async receive(
    account: DownloadAccount,
    entry: DownloadManifestEntry,
    response: TransferHttpResponse,
    start: number,
    signal: AbortSignal,
    onReceived: (position: number) => void,
  ): Promise<number> {
    const limit = entry.sizeBytes > 0 ? entry.sizeBytes : null;
    const file = await open(partOf(entry), response.status === 200 ? 'w' : 'r+');
    let position = start;
    let unchecked = 0;
    let notifiedAt = Date.now();
    let savedAt = notifiedAt;
    try {
      for await (const chunk of response.body) {
        signal.throwIfAborted();
        if (limit !== null && position + chunk.length > limit) {
          throw new TransferError('The server sent more than it announced', 'size_exceeded');
        }
        unchecked += chunk.length;
        if (limit === null || unchecked >= SPACE_CHECK_BYTES) {
          await this.requireSpace(entry, position, chunk.length);
          unchecked = 0;
        }
        for (let written = 0; written < chunk.length;) {
          const { bytesWritten } = await file.write(chunk, written, chunk.length - written, position + written);
          if (bytesWritten <= 0) throw new TransferError('Could not write the download', 'folder_unavailable');
          written += bytesWritten;
        }
        position += chunk.length;
        entry.receivedBytes = position;
        onReceived(position);
        const time = Date.now();
        if (time - notifiedAt < NOTIFY_MS) continue;
        notifiedAt = time;
        const save = time - savedAt >= SAVE_MS;
        if (save) savedAt = time;
        this.publish(account, entry, save);
      }
    } finally {
      await file.close();
    }
    return position;
  }

  private async complete(account: DownloadAccount, entry: DownloadManifestEntry, signal: AbortSignal): Promise<void> {
    if (await hashFile(partOf(entry), signal) !== entry.sha256) {
      throw new TransferError('The file does not have the announced SHA-256', 'checksum_mismatch');
    }
    await rename(partOf(entry), entry.path);
    entry.sizeBytes = (await stat(entry.path)).size;
    entry.receivedBytes = entry.sizeBytes;
    const tracks = await this.reader.read(entry.path, entry.trackHints).catch((error: unknown) => {
      mainLog.warn('Could not read the tracks of a download', { downloadId: entry.downloadId, error });
      return tracksFromHints(entry.trackHints);
    });
    this.publish(account, { ...entry, ...tracks, status: 'ready' });
  }

  /** Records how a transfer ended without the file. */
  private async settle(
    account: DownloadAccount,
    downloadId: string,
    end: Pick<DownloadManifestEntry, 'status'> & Partial<Pick<DownloadManifestEntry, 'pauseReason' | 'failure'>>,
  ): Promise<void> {
    const entry = this.manifest.entry(account, downloadId);
    if (entry === null || entry.status === 'ready') return;
    if (end.failure === 'size_exceeded') await rm(partOf(entry), { force: true }).catch(() => undefined);
    this.publish(account, { ...entry, ...end, receivedBytes: await fileSize(partOf(entry)) });
  }

  private async requireSpace(entry: DownloadManifestEntry, position: number, next = 0): Promise<void> {
    const needed = entry.sizeBytes > 0 ? entry.sizeBytes - position : next;
    if (needed <= 0) return;
    const free = await this.freeSpace(entry.folder);
    if (free !== null && free < needed) throw new LowSpaceError('The downloads folder has too little free space');
  }

  private publish(account: DownloadAccount, entry: DownloadManifestEntry, save = true): void {
    this.manifest.put(account, { ...entry, updatedAt: this.now().toISOString() }, false);
    if (save) {
      try {
        this.manifest.save();
      } catch (error) {
        // The state in memory is right, and the next save writes it.
        mainLog.error('Could not save the downloads manifest', error);
      }
    }
    this.options.onChange?.(account, entry.downloadId);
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
    const { title } = raw;
    if (typeof title !== 'string' || title.trim() === '' || title.length > 1000) throw new Error('Invalid download title');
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
    const sha256 = typeof raw.sha256 === 'string' ? raw.sha256.toLowerCase() : '';
    if (!SHA256.test(sha256)) throw new Error('Invalid download SHA-256');
    const original = raw.original === true;
    const extension = downloadExtension(raw.extension, original);
    const sizeBytes = raw.sizeBytes ?? null;
    if (sizeBytes !== null && (typeof sizeBytes !== 'number' || !Number.isSafeInteger(sizeBytes) || sizeBytes < 0)) {
      throw new Error('Invalid download size');
    }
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
  titleKind?: DownloadTitleKind;
  titleId?: string;
  title: string;
  url: string;
  sha256: string;
  original: boolean;
  extension: string;
  sizeBytes: number | null;
  tracks: DownloadTrackHint[];
}

function normalizeTitleKind(value: unknown): DownloadTitleKind {
  if (value === 'movie' || value === 'episode' || value === 'extra') return value;
  throw new Error('Invalid download title kind');
}

function normalizeTrackHints(value: unknown): DownloadTrackHint[] {
  if (!Array.isArray(value) || value.length > 64) throw new Error('Invalid download tracks');
  return value.map((item) => {
    if (typeof item !== 'object' || item === null || Array.isArray(item)) throw new Error('Invalid download track');
    const raw = item as Record<string, unknown>;
    if (raw.kind !== 'audio' && raw.kind !== 'subtitle') throw new Error('Invalid download track');
    if (raw.default !== undefined && typeof raw.default !== 'boolean') throw new Error('Invalid download track');
    return {
      kind: raw.kind,
      language: optionalText(raw.language, 32),
      label: optionalText(raw.label, 200),
      default: raw.default,
    };
  });
}

function optionalText(value: unknown, longest: number): string | null {
  if (value === null || value === undefined) return null;
  if (typeof value !== 'string' || value.length > longest) throw new Error('Invalid download track');
  return value;
}

function partOf(entry: DownloadManifestEntry): string {
  return `${entry.path}.part`;
}

/** Whether a missing entry's finished file is back in its place. */
export async function isStoredFile(entry: DownloadManifestEntry): Promise<boolean> {
  const found = await stat(entry.path).catch(() => null);
  return found !== null && found.isFile() && found.size === entry.sizeBytes;
}

async function fileSize(path: string): Promise<number> {
  return (await stat(path).catch(() => null))?.size ?? 0;
}

async function hashFile(path: string, signal: AbortSignal): Promise<string> {
  const hash = createHash('sha256');
  for await (const chunk of createReadStream(path, { signal })) hash.update(chunk as Buffer);
  return hash.digest('hex');
}

function rangeHeaders(existing: number, etag: string | null): Record<string, string> {
  if (existing === 0) return {};
  return { Range: `bytes=${existing}-`, ...(etag === null ? {} : { 'If-Range': etag }) };
}

/** Where the answer's body starts, and the size of the whole file when the server says it. */
function responseRange(response: TransferHttpResponse, existing: number): { start: number; total: number | null } {
  const { status, headers } = response;
  if (status === 200) {
    const length = headers.contentLength?.trim() ?? '';
    return { start: 0, total: /^\d+$/.test(length) ? Number(length) : null };
  }
  if (status !== 206) {
    throw new TransferError(`HTTP ${status}`, 'http_error', status >= 500 || status === 408 || status === 429);
  }
  const range = /^bytes (\d+)-\d+\/(\d+|\*)$/.exec(headers.contentRange?.trim() ?? '');
  if (range === null || Number(range[1]) !== existing) throw new TransferError('Invalid range response', 'http_error');
  return { start: existing, total: range[2] === '*' ? null : Number(range[2]) };
}

function errorCode(error: unknown): string {
  const code = (error as { code?: unknown } | null)?.code;
  return typeof code === 'string' ? code : '';
}

function failureOf(error: unknown): { failure: DownloadFailure; retryable: boolean } {
  if (error instanceof TransferError) return error;
  if (FOLDER_ERRORS.has(errorCode(error))) return { failure: 'folder_unavailable', retryable: false };
  return { failure: 'network_error', retryable: true };
}

async function waitFor(milliseconds: number, signal: AbortSignal): Promise<void> {
  await delay(milliseconds, undefined, { signal }).catch(() => undefined);
}

function taskKey(account: DownloadAccount, downloadId: string): string {
  return `${scopeKey(account)}|${downloadId}`;
}
