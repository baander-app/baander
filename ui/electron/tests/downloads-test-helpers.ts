import { createHash } from 'node:crypto';
import { mkdir, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TransferHttpResponse, TransferRequest } from '../src/main/services/downloads/httpRequest.ts';
import { DownloadService } from '../src/main/services/downloads/DownloadService.ts';
import type { DownloadManifestEntry, StartDownloadTransferRequest } from '../src/main/services/downloads/types.ts';

export const ACCOUNT = { serverOrigin: 'https://media.baander.app', userId: 'UserPublicIdentity001' };
export const OTHER_ACCOUNT = { serverOrigin: 'https://media.baander.app', userId: 'UserPublicIdentity002' };

export function downloadId(number: number): string {
  return `DownloadPublicId${String(number).padStart(5, '0')}`;
}

export function videoId(number: number): string {
  return `VideoPublicIdentity${String(number).padStart(3, '0')}`;
}

export function sha256(bytes: Uint8Array | string): string {
  return createHash('sha256').update(bytes).digest('hex');
}

export async function tempRoot(prefix = 'baander-download-service-'): Promise<string> {
  return mkdtemp(join(tmpdir(), prefix));
}

export async function removeRoot(root: string): Promise<void> {
  await rm(root, { recursive: true, force: true });
}

export class FakeRemote {
  content: Buffer;
  etag: string;
  headers: Array<Record<string, string>> = [];
  statuses: number[] = [];
  chunkSize = 16 * 1024;
  holdAt: number | null = null;
  reached: Promise<void>;
  private markReached: (() => void) | null = null;

  constructor(content: Buffer | string, etag = 'W/"version-one"') {
    this.content = Buffer.isBuffer(content) ? content : Buffer.from(content);
    this.etag = etag;
    this.reached = new Promise((resolve) => { this.markReached = resolve; });
  }

  hold(position: number): Promise<void> {
    this.holdAt = position;
    this.reached = new Promise((resolve) => { this.markReached = resolve; });
    return this.reached;
  }

  readonly request: TransferRequest = async (_url, options) => {
    this.headers.push({ ...options.headers });
    const range = options.headers.Range;
    const ifRange = options.headers['If-Range'];
    let status = 200;
    let start = 0;
    if (range !== undefined) {
      if (ifRange === undefined || ifRange === this.etag) {
        const match = /^bytes=(\d+)-$/.exec(range);
        if (match === null) throw new Error(`Unsupported range ${range}`);
        start = Number(match[1]);
        if (start >= this.content.length) {
          this.statuses.push(416);
          return {
            status: 416,
            headers: { etag: this.etag, contentLength: null, contentRange: `bytes */${this.content.length}` },
            body: (async function* () {})()
          };
        }
        status = 206;
      }
    }
    this.statuses.push(status);
    const total = this.content.length;
    const remote = this;
    const body = (async function* () {
      let position = start;
      while (position < total) {
        const end = Math.min(total, position + remote.chunkSize);
        yield new Uint8Array(remote.content.subarray(position, end));
        position = end;
        if (remote.holdAt !== null && position >= remote.holdAt) {
          remote.holdAt = null;
          remote.markReached?.();
          await new Promise<void>((resolve) => {
            if (options.signal.aborted) resolve();
            else options.signal.addEventListener('abort', () => resolve(), { once: true });
          });
          if (options.signal.aborted) throw new DOMException('Aborted', 'AbortError');
        }
      }
    })();
    return {
      status,
      headers: {
        etag: this.etag,
        contentLength: String(total - start),
        contentRange: status === 206 ? `bytes ${start}-${total - 1}/${total}` : null,
      },
      body,
    } satisfies TransferHttpResponse;
  };
}

export interface ServiceFixture {
  service: DownloadService;
  root: string;
  folder: string;
  userData: string;
  revealed: string[];
  remote: FakeRemote;
  start: (input?: Partial<StartDownloadTransferRequest>) => Promise<DownloadManifestEntry>;
}

export async function makeService(content: Buffer | string = 'download bytes', options: {
  root?: string;
  etag?: string;
  freeBytes?: number;
  request?: TransferRequest;
  now?: () => Date;
} = {}): Promise<ServiceFixture> {
  const root = options.root ?? await tempRoot();
  const folder = join(root, 'Videos', 'Baander');
  const userData = join(root, 'userData');
  await mkdir(folder, { recursive: true });
  const revealed: string[] = [];
  const remote = new FakeRemote(content, options.etag);
  const service = new DownloadService({
    userDataDir: userData,
    defaultFolder: folder,
    request: options.request ?? remote.request,
    freeSpace: async () => options.freeBytes ?? 1024 ** 4,
    reveal: (path) => { revealed.push(path); },
    now: options.now,
  });
  const start: ServiceFixture['start'] = async (input = {}) =>
    service.startTransfer({
      account: ACCOUNT,
      downloadId: downloadId(1),
      videoPublicId: videoId(1),
      url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(1)}/file?chain=chain&token=token`,
      sha256: sha256(content),
      title: 'A Movie',
      extension: 'mp4',
      ...input,
    });
  return { service, root, folder, userData, revealed, remote, start };
}
