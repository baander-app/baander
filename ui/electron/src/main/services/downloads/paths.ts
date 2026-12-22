import { existsSync } from 'node:fs';
import { join } from 'node:path';

const ID_PATTERN = /^[0-9A-Za-z_-]{1,128}$/;
const EXTENSIONS = new Set(['mp4', 'm4v', 'mov', 'mkv', 'webm']);
const RESERVED = /^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i;

export function validId(value: unknown, what: string): string {
  if (typeof value !== 'string' || !ID_PATTERN.test(value)) throw new Error(`Invalid ${what}`);
  return value;
}

export function normalizedAccount(value: unknown): DownloadAccountShape {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) throw new Error('Invalid download account');
  const { serverOrigin, userId } = value as Record<string, unknown>;
  if (typeof serverOrigin !== 'string') throw new Error('Invalid download account');
  let url: URL;
  try {
    url = new URL(serverOrigin);
  } catch {
    throw new Error('Invalid download account');
  }
  if ((url.protocol !== 'http:' && url.protocol !== 'https:') || url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
    throw new Error('Invalid download account');
  }
  return { serverOrigin: url.origin, userId: validId(userId, 'download account') };
}

type DownloadAccountShape = { serverOrigin: string; userId: string };

export function scopeKey(account: DownloadAccountShape): string {
  return `${account.serverOrigin}|${account.userId}`;
}

/** Normalizes the extension allowlist; an Original may carry its own media extension. */
export function downloadExtension(extension: unknown, original: boolean): string {
  const candidate = typeof extension === 'string'
    ? extension.trim().toLowerCase().replace(/^\./, '')
    : 'mp4';
  if (candidate === 'mp4') return '.mp4';
  if (original && EXTENSIONS.has(candidate)) return `.${candidate}`;
  throw new Error('Invalid download extension');
}

/** A title on a disk that stays inside the downloads folder on every supported systems' rules. */
export function safeFileStem(title: string): string {
  const cleaned = title
    .normalize('NFC')
    // eslint-disable-next-line no-control-regex
    .replace(/[\u0000-\u001f\u007f<>:"/\\|?*]+/g, ' ')
    .replace(/\.{2,}/g, ' ')
    .replace(/^[.\s]+|[.\s]+$/g, '')
    .replace(/\s+/g, ' ')
    .trim();
  const stem = cleaned === '' || RESERVED.test(cleaned) ? 'download' : cleaned;
  return stem.slice(0, 120).replace(/[.\s]+$/g, '') || 'download';
}

/** Picks a file name in the folder that no manifest entry or existing file uses, adding a numeric suffix. */
export function chooseFileName(folder: string, title: string, extension: string, usedPaths: ReadonlySet<string>): string {
  const stem = safeFileStem(title);
  for (let suffix = 1; suffix < 10_000; suffix += 1) {
    const fileName = `${stem}${suffix === 1 ? '' : ` (${suffix})`}${extension}`;
    const path = join(folder, fileName);
    if (!usedPaths.has(path) && !existsSync(path) && !existsSync(`${path}.part`)) return fileName;
  }
  throw new Error('No free file name in the downloads folder');
}
