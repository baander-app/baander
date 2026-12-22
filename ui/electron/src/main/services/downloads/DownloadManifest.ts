import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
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

const EMPTY: StoredState = { version: 1, scopes: {} };

/** The per-account downloads manifest and offline progress queue, persisted atomically in userData. */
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

  put(account: DownloadAccount, entry: DownloadManifestEntry, persist = true): DownloadManifestEntry {
    this.account(account).entries[entry.downloadId] = clone(entry);
    if (persist) this.save();
    return clone(entry);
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
    const found: DownloadAccount[] = [];
    for (const [scope, state] of Object.entries(this.state.scopes)) {
      if (Object.keys(state.entries).length === 0 && Object.keys(state.progress).length === 0) continue;
      const separator = scope.lastIndexOf('|');
      if (separator < 1) continue;
      found.push({ serverOrigin: scope.slice(0, separator), userId: scope.slice(separator + 1) });
    }
    return found.sort((left, right) => left.serverOrigin.localeCompare(right.serverOrigin)
      || left.userId.localeCompare(right.userId));
  }

  allEntries(): Array<{ account: DownloadAccount; entry: DownloadManifestEntry }> {
    const found: Array<{ account: DownloadAccount; entry: DownloadManifestEntry }> = [];
    for (const [scope, state] of Object.entries(this.state.scopes)) {
      const separator = scope.lastIndexOf('|');
      if (separator < 1) continue;
      const scopeAccount: DownloadAccount = { serverOrigin: scope.slice(0, separator), userId: scope.slice(separator + 1) };
      for (const entry of Object.values(state.entries)) found.push({ account: scopeAccount, entry: clone(entry) });
    }
    return found;
  }

  findById(downloadId: string): { account: DownloadAccount; entry: DownloadManifestEntry } | null {
    return this.allEntries().find(({ entry }) => entry.downloadId === downloadId) ?? null;
  }

  progress(account: DownloadAccount): OfflineProgressReport[] {
    return Object.values(this.account(account).progress).map((report) => ({ ...report }));
  }

  setProgress(account: DownloadAccount, videoPublicId: string, report: OfflineProgressReport | null): void {
    const state = this.account(account);
    if (report === null) delete state.progress[videoPublicId];
    else state.progress[videoPublicId] = { ...report };
    this.save();
  }

  save(): void {
    mkdirSync(dirname(this.storePath), { recursive: true });
    const temporary = `${this.storePath}.tmp`;
    writeFileSync(temporary, JSON.stringify(this.state, null, 2), 'utf8');
    renameSync(temporary, this.storePath);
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

  private load(): StoredState {
    try {
      const parsed = JSON.parse(readFileSync(this.storePath, 'utf8')) as Partial<StoredState>;
      if (parsed.version !== 1 || typeof parsed.scopes !== 'object' || parsed.scopes === null) return structuredClone(EMPTY);
      const scopes: Record<string, AccountState> = {};
      for (const [key, value] of Object.entries(parsed.scopes)) {
        if (typeof value !== 'object' || value === null) continue;
        const state = value as Partial<AccountState>;
        const entries: Record<string, DownloadManifestEntry> = {};
        for (const [id, entry] of Object.entries(state.entries ?? {})) {
          if (typeof entry !== 'object' || entry === null) continue;
          const recovered = { ...(entry as DownloadManifestEntry) };
          if (recovered.status === 'transferring') {
            recovered.status = 'paused';
            recovered.pauseReason = 'interrupted';
          }
          entries[id] = recovered;
        }
        scopes[key] = { entries, progress: typeof state.progress === 'object' && state.progress !== null ? state.progress : {} };
      }
      return {
        version: 1,
        folder: typeof parsed.folder === 'string' && parsed.folder !== '' ? parsed.folder : undefined,
        scopes,
      };
    } catch {
      return structuredClone(EMPTY);
    }
  }
}

function clone(entry: DownloadManifestEntry): DownloadManifestEntry {
  return structuredClone(entry);
}
