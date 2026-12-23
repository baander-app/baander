import { closeSync, fsyncSync, mkdirSync, openSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { mainLog } from '../../log';
import type {
  DownloadAccount,
  DownloadManifestEntry,
  OfflineProgressReport,
} from './types';
import { normalizedAccount, scopeKey } from './paths';

interface AccountState {
  entries: Record<string, DownloadManifestEntry>;
  progress: Record<string, OfflineProgressReport>;
}

interface StoredState {
  version: 1;
  folder?: string;
  scopes: Record<string, AccountState>;
}

/**
 * The per-account downloads manifest and offline progress queue, persisted in userData. Each save
 * keeps the version before it as `.bak`, which a start without a readable manifest continues from.
 */
export class DownloadManifest {
  private state: StoredState;

  constructor(
    private readonly storePath: string,
    private readonly defaultFolder: string,
  ) {
    this.state = this.load();
  }

  getFolder(): string {
    return this.state.folder ?? this.defaultFolder;
  }

  setFolder(folder: string): void {
    this.state.folder = folder;
    this.save();
  }

  entries(account: DownloadAccount): DownloadManifestEntry[] {
    return Object.values(this.account(account).entries).map(clone);
  }

  entry(account: DownloadAccount, downloadId: string): DownloadManifestEntry | null {
    const found = this.account(account).entries[downloadId];
    return found === undefined ? null : clone(found);
  }

  put(account: DownloadAccount, entry: DownloadManifestEntry, persist = true): void {
    this.account(account).entries[entry.downloadId] = clone(entry);
    if (persist) this.save();
  }

  remove(account: DownloadAccount, downloadId: string): boolean {
    const state = this.account(account);
    if (!(downloadId in state.entries)) return false;
    delete state.entries[downloadId];
    this.save();
    return true;
  }

  /** Accounts whose manifests hold downloads or pending offline progress, in a stable order. */
  accounts(): DownloadAccount[] {
    return this.scopes()
      .filter(({ state }) => Object.keys(state.entries).length > 0 || Object.keys(state.progress).length > 0)
      .map(({ account }) => account)
      .sort((left, right) => left.serverOrigin.localeCompare(right.serverOrigin) || left.userId.localeCompare(right.userId));
  }

  allEntries(): Array<{ account: DownloadAccount; entry: DownloadManifestEntry }> {
    return this.scopes().flatMap(({ account, state }) =>
      Object.values(state.entries).map((entry) => ({ account, entry: clone(entry) })));
  }

  findById(downloadId: string): DownloadManifestEntry | null {
    const found = this.scopes().find(({ state }) => Object.hasOwn(state.entries, downloadId));
    return found === undefined ? null : clone(found.state.entries[downloadId]!);
  }

  progress(account: DownloadAccount): OfflineProgressReport[] {
    return Object.values(this.account(account).progress).map((report) => ({ ...report }));
  }

  /** Queues the report, and keeps its position with the video's files so that it outlives the queue. */
  putProgress(account: DownloadAccount, report: OfflineProgressReport): void {
    const state = this.account(account);
    state.progress[report.videoPublicId] = { ...report };
    for (const entry of Object.values(state.entries)) {
      if (entry.videoPublicId !== report.videoPublicId) continue;
      if (report.action === 'end') delete entry.resumePosition;
      else entry.resumePosition = report.positionSeconds;
    }
    this.save();
  }

  removeProgress(account: DownloadAccount, videoPublicId: string): void {
    delete this.account(account).progress[videoPublicId];
    this.save();
  }

  save(): void {
    mkdirSync(dirname(this.storePath), { recursive: true });
    const temporary = `${this.storePath}.tmp`;
    const file = openSync(temporary, 'w');
    try {
      writeFileSync(file, JSON.stringify(this.state, null, 2), 'utf8');
      fsyncSync(file);
    } finally {
      closeSync(file);
    }
    renameExisting(this.storePath, this.backupPath);
    renameSync(temporary, this.storePath);
  }

  private get backupPath(): string {
    return `${this.storePath}.bak`;
  }

  private scopes(): Array<{ account: DownloadAccount; state: AccountState }> {
    return Object.entries(this.state.scopes).flatMap(([scope, state]) => {
      const separator = scope.lastIndexOf('|');
      if (separator < 1) return [];
      return [{ account: { serverOrigin: scope.slice(0, separator), userId: scope.slice(separator + 1) }, state }];
    });
  }

  private account(account: DownloadAccount): AccountState {
    const normalized = normalizedAccount(account);
    const key = scopeKey(normalized);
    let state = this.state.scopes[key];
    if (state === undefined) {
      state = { entries: {}, progress: {} };
      this.state.scopes[key] = state;
    }
    return state;
  }

  /** The newest readable version. A damaged one is put aside, where a save does not overwrite it. */
  private load(): StoredState {
    for (const path of [this.storePath, this.backupPath]) {
      try {
        return parseState(readFileSync(path, 'utf8'));
      } catch (error) {
        if ((error as NodeJS.ErrnoException).code === 'ENOENT') continue;
        mainLog.error('Could not read the downloads manifest', { path, error });
        renameExisting(path, `${path}.damaged-${Date.now()}`);
      }
    }
    return { version: 1, scopes: {} };
  }
}

function parseState(text: string): StoredState {
  const parsed = JSON.parse(text) as Partial<StoredState> | null;
  if (parsed?.version !== 1 || !isRecord(parsed.scopes)) throw new Error('The downloads manifest is damaged');
  const scopes: Record<string, AccountState> = {};
  for (const [key, state] of Object.entries(parsed.scopes)) {
    if (!isRecord(state)) continue;
    const entries = Object.entries(isRecord(state.entries) ? state.entries : {}).filter(([, entry]) => isRecord(entry));
    scopes[key] = {
      entries: Object.fromEntries(entries.map(([id, entry]) => [id, interrupted(entry)])),
      progress: isRecord(state.progress) ? state.progress : {},
    };
  }
  return {
    version: 1,
    folder: typeof parsed.folder === 'string' && parsed.folder !== '' ? parsed.folder : undefined,
    scopes,
  };
}

/** No transfer outlives the app, so one that was running has been cut off. */
function interrupted(entry: DownloadManifestEntry): DownloadManifestEntry {
  return entry.status === 'transferring' ? { ...entry, status: 'paused', pauseReason: 'interrupted' } : entry;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function renameExisting(from: string, to: string): void {
  try {
    renameSync(from, to);
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code !== 'ENOENT') throw error;
  }
}

function clone(entry: DownloadManifestEntry): DownloadManifestEntry {
  return structuredClone(entry);
}
