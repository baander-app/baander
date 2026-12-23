import { protocol, type CustomScheme } from 'electron';
import { open, realpath, type FileHandle } from 'node:fs/promises';
import { extname, isAbsolute, relative, sep } from 'node:path';
import { Readable } from 'node:stream';

const MEDIA_SCHEME = 'baander-media';

export const mediaScheme: CustomScheme = {
  scheme: MEDIA_SCHEME,
  privileges: {
    standard: true,
    secure: true,
    stream: true,
  },
};

/** A finished download on disk: the downloads folder it was saved into, and the file's absolute path. */
export type StoredDownloadFile = {
  folder: string;
  path: string;
};

export type DownloadFiles = {
  fileFor: (downloadId: string) => Promise<StoredDownloadFile | undefined>;
};

type ByteRange = {
  start: number;
  end: number;
};

type OpenFile = {
  handle: FileHandle;
  size: number;
};

const DOWNLOAD_HOST = 'download';
const DOWNLOAD_PATH = /^\/([0-9A-Za-z_-]{21})$/;

const CONTENT_TYPES: Record<string, string> = {
  '.mp4': 'video/mp4',
  '.m4v': 'video/mp4',
  '.mov': 'video/quicktime',
  '.mkv': 'video/x-matroska',
  '.webm': 'video/webm',
};

function downloadId(url: string): string | undefined {
  const parsed = URL.parse(url);
  if (parsed?.protocol !== `${MEDIA_SCHEME}:` || parsed.host !== DOWNLOAD_HOST) return undefined;
  return DOWNLOAD_PATH.exec(parsed.pathname)?.[1];
}

async function containedPath({ folder, path }: StoredDownloadFile): Promise<string | undefined> {
  if (!isAbsolute(folder) || !isAbsolute(path)) return undefined;
  try {
    const [realFolder, realFile] = await Promise.all([realpath(folder), realpath(path)]);
    const inside = relative(realFolder, realFile);
    const escapes = inside === '' || inside === '..' || inside.startsWith(`..${sep}`) || isAbsolute(inside);
    return escapes ? undefined : realFile;
  } catch {
    return undefined;
  }
}

async function openRegularFile(path: string): Promise<OpenFile | undefined> {
  const handle = await open(path, 'r').catch(() => undefined);
  if (handle === undefined) return undefined;
  const stats = await handle.stat().catch(() => undefined);
  if (stats?.isFile()) return { handle, size: stats.size };
  await handle.close();
  return undefined;
}

function byteRange(header: string | null, size: number): ByteRange | 'unsatisfiable' | undefined {
  const match = header === null ? null : /^bytes=(\d*)-(\d*)$/.exec(header.trim());
  if (!match || (match[1] === '' && match[2] === '')) return undefined;
  const [, first, last] = match;

  if (first === '') {
    const length = Number(last);
    return length > 0 && size > 0 ? { start: Math.max(0, size - length), end: size - 1 } : 'unsatisfiable';
  }

  const start = Number(first);
  const end = last === '' ? size - 1 : Number(last);
  if (last !== '' && end < start) return undefined;
  if (start >= size) return 'unsatisfiable';
  return { start, end: Math.min(end, size - 1) };
}

export function createMediaHandler(downloads: DownloadFiles): (request: Request) => Promise<Response> {
  return async (request) => {
    if (request.method !== 'GET') return new Response(null, { status: 405, headers: { Allow: 'GET' } });

    const id = downloadId(request.url);
    const stored = id === undefined ? undefined : await downloads.fileFor(id);
    const path = stored === undefined ? undefined : await containedPath(stored);
    const file = path === undefined ? undefined : await openRegularFile(path);
    if (path === undefined || file === undefined) return new Response('Not found', { status: 404 });

    const headers = new Headers({
      'Accept-Ranges': 'bytes',
      'Content-Type': CONTENT_TYPES[extname(path).toLowerCase()] ?? 'application/octet-stream',
    });
    const range = byteRange(request.headers.get('Range'), file.size);

    if (range === 'unsatisfiable') {
      await file.handle.close();
      headers.set('Content-Range', `bytes */${file.size}`);
      return new Response(null, { status: 416, headers });
    }

    const body = Readable.toWeb(file.handle.createReadStream(range ?? {})) as ReadableStream<Uint8Array>;
    if (range === undefined) {
      headers.set('Content-Length', String(file.size));
      return new Response(body, { status: 200, headers });
    }

    headers.set('Content-Length', String(range.end - range.start + 1));
    headers.set('Content-Range', `bytes ${range.start}-${range.end}/${file.size}`);
    return new Response(body, { status: 206, headers });
  };
}

export function registerMediaProtocol(downloads: DownloadFiles): void {
  protocol.handle(MEDIA_SCHEME, createMediaHandler(downloads));
}
