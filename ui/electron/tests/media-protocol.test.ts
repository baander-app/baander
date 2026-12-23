import assert from 'node:assert/strict';
import { mkdir, mkdtemp, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, mock, test } from 'node:test';

mock.module('electron', {
  exports: {
    protocol: {
      handle() {},
    },
  },
});

const { createMediaHandler } = await import('../src/main/protocols/baander-media.ts');

const root = await mkdtemp(join(tmpdir(), 'baander-media-protocol-'));
after(() => rm(root, { recursive: true, force: true }));

const folder = join(root, 'Videos', 'Baander');
const outside = join(root, 'outside');
await mkdir(folder, { recursive: true });
await mkdir(outside, { recursive: true });

const bytes = Buffer.from('0123456789abcdefghij');
const film = join(folder, 'Face_Off (1997).mp4');
const original = join(folder, 'Face_Off (1997).mov');
const secret = join(outside, 'secret.mp4');
await writeFile(film, bytes);
await writeFile(original, bytes);
await writeFile(secret, Buffer.from('outside the downloads folder'));
await symlink(secret, join(folder, 'linked.mp4'));
await symlink(folder, join(root, 'linked-folder'));

const ids = {
  film: 'FilmFilmFilmFilmFilm1',
  original: 'OriginalOriginalOrig1',
  absolute: 'AbsoluteAbsoluteAbso1',
  dotDot: 'DotDotDotDotDotDotDo1',
  symlink: 'SymlinkSymlinkSymlin1',
  relative: 'RelativeRelativeRela1',
  folderItself: 'FolderFolderFolderFo1',
  missing: 'MissingMissingMissin1',
  linkedFolder: 'LinkedFolderLinkedFo1',
  unknown: 'UnknownUnknownUnknow1',
};

const entries = new Map([
  [ids.film, { folder, path: film }],
  [ids.original, { folder, path: original }],
  [ids.absolute, { folder, path: secret }],
  [ids.dotDot, { folder, path: `${folder}/../outside/secret.mp4` }],
  [ids.symlink, { folder, path: join(folder, 'linked.mp4') }],
  [ids.relative, { folder, path: 'Face_Off (1997).mp4' }],
  [ids.folderItself, { folder, path: folder }],
  [ids.missing, { folder, path: join(folder, 'gone.mp4') }],
  [ids.linkedFolder, { folder: join(root, 'linked-folder'), path: join(root, 'linked-folder', 'Face_Off (1997).mp4') }],
]);

const lookups: string[] = [];
const handler = createMediaHandler({
  fileFor: async (downloadId: string) => {
    lookups.push(downloadId);
    return entries.get(downloadId);
  },
});

function request(id: string, init: RequestInit & { range?: string } = {}) {
  const headers = new Headers(init.headers);
  if (init.range) headers.set('Range', init.range);
  return new Request(`baander-media://download/${id}`, { ...init, headers });
}

async function body(response: Response) {
  return Buffer.from(await response.arrayBuffer()).toString();
}

test('a range request for a stored download answers 206 with that slice', async () => {
  const response = await handler(request(ids.film, { range: 'bytes=2-5' }));

  assert.equal(response.status, 206);
  assert.equal(response.headers.get('Content-Range'), `bytes 2-5/${bytes.length}`);
  assert.equal(response.headers.get('Content-Length'), '4');
  assert.equal(response.headers.get('Accept-Ranges'), 'bytes');
  assert.equal(response.headers.get('Content-Type'), 'video/mp4');
  assert.equal(await body(response), '2345');
});

test('an original in another container is served as that container', async () => {
  const response = await handler(request(ids.original));
  assert.equal(response.headers.get('Content-Type'), 'video/quicktime');
  assert.equal(await body(response), bytes.toString());
});

test('open-ended and suffix ranges answer from the end of the file', async () => {
  const open = await handler(request(ids.film, { range: 'bytes=16-' }));
  assert.equal(open.status, 206);
  assert.equal(open.headers.get('Content-Range'), `bytes 16-19/${bytes.length}`);
  assert.equal(await body(open), 'ghij');

  const suffix = await handler(request(ids.film, { range: 'bytes=-3' }));
  assert.equal(suffix.status, 206);
  assert.equal(suffix.headers.get('Content-Range'), `bytes 17-19/${bytes.length}`);
  assert.equal(await body(suffix), 'hij');

  const pastEnd = await handler(request(ids.film, { range: 'bytes=18-400' }));
  assert.equal(pastEnd.status, 206);
  assert.equal(pastEnd.headers.get('Content-Range'), `bytes 18-19/${bytes.length}`);
  assert.equal(await body(pastEnd), 'ij');
});

test('a request without a usable range answers the whole file', async () => {
  for (const range of [undefined, 'bytes=5-2', 'bytes=-', 'items=0-1', 'bytes=0-1,4-5']) {
    const response = await handler(request(ids.film, { range }));
    assert.equal(response.status, 200, String(range));
    assert.equal(response.headers.get('Content-Length'), String(bytes.length));
    assert.equal(response.headers.get('Accept-Ranges'), 'bytes');
    assert.equal(await body(response), bytes.toString());
  }
});

test('a range that starts past the end answers 416 with the file size', async () => {
  for (const range of ['bytes=20-', 'bytes=-0']) {
    const response = await handler(request(ids.film, { range }));
    assert.equal(response.status, 416, range);
    assert.equal(response.headers.get('Content-Range'), `bytes */${bytes.length}`);
  }
});

test('a downloads folder reached through a symlink still serves its files', async () => {
  const response = await handler(request(ids.linkedFolder, { range: 'bytes=0-1' }));

  assert.equal(response.status, 206);
  assert.equal(await body(response), '01');
});

test('a URL that does not name exactly one download id is refused before any lookup', async () => {
  lookups.length = 0;
  for (const url of [
    'baander-media://download/..%2F..%2Foutside%2Fsecret.mp4',
    'baander-media://download/%2Fetc%2Fpasswd',
    'baander-media://download/..%5C..%5Coutside%5Csecret.mp4',
    'baander-media://download/%2e%2e%2f%2e%2e%2fsecret',
    `baander-media://download/${ids.film}%2F..`,
    `baander-media://download/${ids.film}/extra`,
    `baander-media://download/${ids.film.slice(1)}`,
    `baander-media://download/${ids.film}0`,
    `baander-media://download/${ids.film.slice(1)}.`,
    'baander-media:///etc/passwd',
    `baander-media:///${ids.film}`,
    `baander-media://elsewhere/${ids.film}`,
    `baander-media://download/${encodeURIComponent(secret)}`,
  ]) {
    const response = await handler(new Request(url));
    assert.equal(response.status, 404, url);
  }
  assert.deepEqual(lookups, []);
});

test('an id the manifest does not know is not found', async () => {
  const response = await handler(request(ids.unknown));

  assert.equal(response.status, 404);
});

test('a stored path outside its downloads folder is refused', async () => {
  for (const [name, id] of [
    ['an absolute path elsewhere', ids.absolute],
    ['a path through ..', ids.dotDot],
    ['a symlink out of the folder', ids.symlink],
    ['a relative path', ids.relative],
    ['the folder itself', ids.folderItself],
    ['a file that is gone', ids.missing],
  ] as const) {
    const response = await handler(request(id, { range: 'bytes=0-' }));
    assert.equal(response.status, 404, name);
    assert.doesNotMatch(await body(response), /outside the downloads folder/, name);
  }
});

test('only GET is served', async () => {
  for (const method of ['POST', 'PUT', 'DELETE']) {
    const response = await handler(request(ids.film, { method }));
    assert.equal(response.status, 405, method);
  }
});
