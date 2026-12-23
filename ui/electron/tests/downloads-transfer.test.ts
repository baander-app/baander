import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { existsSync } from 'node:fs';
import { chmod, readFile, stat, writeFile } from 'node:fs/promises';
import { basename, join } from 'node:path';
import { promisify } from 'node:util';
import { afterEach, test } from 'node:test';
import type { TransferHttpResponse, TransferRequest } from '../src/main/services/downloads/httpRequest.ts';
import {
  ACCOUNT,
  downloadId,
  makeService,
  removeRoot,
  sha256,
  tempRoot,
  videoId,
} from './downloads-test-helpers.ts';

const roots: string[] = [];
afterEach(async () => {
  for (const root of roots.splice(0)) await removeRoot(root);
});

function requestFor(id: string, content: Uint8Array | string) {
  return {
    account: ACCOUNT,
    downloadId: id,
    videoPublicId: videoId(10),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${id}/file?chain=chain&token=token`,
    sha256: sha256(content),
    title: 'Resume Film',
    extension: 'mp4',
    sizeBytes: typeof content === 'string' ? Buffer.byteLength(content) : content.byteLength,
  };
}

test('an interrupted transfer resumes with Range and If-Range after a restart and completes', async () => {
  const root = await tempRoot('baander-resume-');
  roots.push(root);
  const content = Buffer.alloc(512 * 1024);
  for (let index = 0; index < content.length; index += 1) content[index] = index % 251;
  const realSha = sha256(content);
  const { service, remote, folder } = await makeService(content, { root });
  const input = { ...requestFor(downloadId(60), content), sha256: realSha };
  const reached = remote.hold(Math.floor(content.length * 0.4));
  const started = await service.startTransfer(input);
  await reached;
  await service.pauseTransfer(ACCOUNT, started.downloadId);
  await service.waitForIdle(ACCOUNT, started.downloadId);

  const paused = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(paused);
  assert.equal(paused.status, 'paused');
  assert.equal(paused.pauseReason, 'user');
  assert.ok(paused.receivedBytes >= Math.floor(content.length * 0.4));
  assert.ok(paused.receivedBytes < content.length);
  const partPath = join(folder, 'Resume Film.mp4.part');
  assert.equal(existsSync(partPath), true);
  assert.equal(existsSync(paused.path), false);

  const restarted = await makeService(content, { root });
  const resumed = await restarted.service.resumeTransfer(ACCOUNT, started.downloadId);
  assert.equal(resumed?.status, 'transferring');
  await restarted.service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await restarted.service.list(ACCOUNT)).downloads[0];
  assert.ok(ready);
  assert.equal(ready.status, 'ready');
  assert.equal(ready.receivedBytes, content.length);
  assert.equal(ready.sizeBytes, content.length);
  assert.deepEqual(await readFile(ready.path), content);
  assert.equal(existsSync(partPath), false);
  assert.deepEqual(restarted.remote.headers, [{ Range: `bytes=${paused.receivedBytes}-`, 'If-Range': 'W/"version-one"' }]);
  assert.deepEqual(restarted.remote.statuses, [206]);
});

test('a changed ETag on resume restarts the transfer from zero', async () => {
  const root = await tempRoot('baander-etag-');
  roots.push(root);
  const original = Buffer.alloc(256 * 1024, 'o');
  const replacement = Buffer.alloc(256 * 1024, 'n');
  const { service, remote } = await makeService(original, { root, etag: 'W/"old"' });
  const input = {
    ...requestFor(downloadId(61), replacement),
    sha256: sha256(replacement),
  };
  const reached = remote.hold(100 * 1024);
  const started = await service.startTransfer(input);
  await reached;
  await service.pauseTransfer(ACCOUNT, started.downloadId);
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const paused = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(paused);
  assert.ok(paused.receivedBytes > 0);

  const restarted = await makeService(replacement, { root, etag: 'W/"new"' });
  await restarted.service.resumeTransfer(ACCOUNT, started.downloadId);
  await restarted.service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await restarted.service.list(ACCOUNT)).downloads[0];
  assert.ok(ready);
  assert.equal(ready.status, 'ready');
  assert.equal(ready.etag, 'W/"new"');
  assert.deepEqual(await readFile(ready.path), replacement);
  assert.deepEqual(restarted.remote.headers, [{ Range: `bytes=${paused.receivedBytes}-`, 'If-Range': 'W/"old"' }]);
  assert.deepEqual(restarted.remote.statuses, [200]);
});

test('a SHA-256 mismatch marks the transfer failed, keeps the partial file, and retries cleanly', async () => {
  const root = await tempRoot('baander-checksum-');
  roots.push(root);
  const content = Buffer.from('the bytes the server actually prepared');
  const { service, folder } = await makeService(content, { root });
  const input = { ...requestFor(downloadId(62), 'different bytes'), sha256: '0'.repeat(64) };
  const started = await service.startTransfer({ ...input, sha256: sha256('wrong content') });
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const failed = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(failed);
  const partPath = join(folder, basename(failed.path) + '.part');
  assert.equal(failed.status, 'failed');
  assert.equal(failed.failure, 'checksum_mismatch');
  assert.equal(existsSync(partPath), true);
  assert.equal(existsSync(failed.path), false);

  const retry = await service.startTransfer({ ...input, downloadId: started.downloadId, sha256: sha256(content) });
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(ready);
  assert.equal(ready.status, 'ready');
  assert.equal(ready.failure, null);
  assert.deepEqual(await readFile(ready.path), content);
  assert.equal(existsSync(partPath), false);
});

test('low free space pauses a transfer with a reason and a later resume continues it', async () => {
  const root = await tempRoot('baander-space-');
  roots.push(root);
  const content = Buffer.alloc(128 * 1024, 's');
  const { service, remote } = await makeService(content, { root, freeBytes: 1024 });
  const input = { ...requestFor(downloadId(63), content), sizeBytes: content.length };
  const started = await service.startTransfer(input);
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const paused = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(paused);
  assert.equal(paused.status, 'paused');
  assert.equal(paused.pauseReason, 'low_space');
  assert.equal(remote.headers.length, 0, 'no request starts while there is no room');

  const restarted = await makeService(content, { root });
  await restarted.service.resumeTransfer(ACCOUNT, started.downloadId);
  await restarted.service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await restarted.service.list(ACCOUNT)).downloads[0];
  assert.ok(ready);
  assert.equal(ready.status, 'ready');
  assert.deepEqual(await readFile(ready.path), content);
});

/** A request that answers each attempt with the next of `answers`, and records its headers. */
function scripted(...answers: Array<Partial<TransferHttpResponse['headers']> & { status: number; body?: string; error?: Error }>) {
  const sent: Array<{ url: string; headers: Record<string, string> }> = [];
  const request: TransferRequest = async (url, { headers }) => {
    sent.push({ url, headers });
    const answer = answers[Math.min(sent.length, answers.length) - 1]!;
    return {
      status: answer.status,
      headers: {
        etag: answer.etag ?? null,
        contentLength: answer.contentLength ?? null,
        contentRange: answer.contentRange ?? null,
      },
      body: (async function* () {
        if (answer.body) yield Buffer.from(answer.body);
        if (answer.error) throw answer.error;
      })(),
    };
  };
  return { sent, request };
}

async function transferred(options: Parameters<typeof makeService>[1], id: number, content: string, input: Record<string, unknown> = {}) {
  const root = options?.root ?? await tempRoot('baander-transfer-');
  roots.push(root);
  const fixture = await makeService(content, { ...options, root });
  await fixture.service.startTransfer({ ...requestFor(downloadId(id), content), ...input });
  await fixture.service.waitForIdle(ACCOUNT, downloadId(id));
  const entry = (await fixture.service.list(ACCOUNT)).downloads.find((item) => item.downloadId === downloadId(id));
  assert.ok(entry);
  return { ...fixture, root, entry, part: `${entry.path}.part` };
}

test('a body longer than the announced size fails the transfer before the extra bytes are written', async () => {
  for (const [name, input, headers] of [
    ['a 200 without Content-Length, against the row’s size', { sizeBytes: 4 }, {}],
    ['a 200 with a smaller Content-Length', {}, { contentLength: '4' }],
  ] as const) {
    const { request } = scripted({ status: 200, body: 'too many bytes', ...headers });
    const { entry, part } = await transferred({ request }, 80, 'too many bytes', input);
    assert.equal(entry.status, 'failed', name);
    assert.equal(entry.failure, 'size_exceeded', name);
    assert.equal(entry.receivedBytes, 0, name);
    assert.equal(existsSync(part), false, `${name}: the partial file is deleted`);
  }

  const { request, sent } = scripted(
    { status: 200, contentLength: '20', body: '0123456789', error: new Error('net::ERR_CONNECTION_RESET') },
    { status: 206, contentRange: 'bytes 10-11/12', body: 'far too many' },
  );
  const { entry, part } = await transferred({ request }, 81, 'content');
  assert.equal(sent[1]?.headers.Range, 'bytes=10-');
  assert.equal(entry.failure, 'size_exceeded', 'a 206 with a smaller total');
  assert.equal(existsSync(part), false);
});

test('a transfer of unknown size stops when the next bytes do not fit on the disk', async () => {
  const { request } = scripted({ status: 200, body: 'more than eight bytes' });
  const { entry, part } = await transferred({ request, freeBytes: 8 }, 82, 'content', { sizeBytes: null });
  assert.equal(entry.status, 'paused');
  assert.equal(entry.pauseReason, 'low_space');
  assert.equal((await stat(part)).size, 0);
});

test('a dropped connection continues by range after a growing wait', async () => {
  const reset = new Error('net::ERR_CONNECTION_RESET');
  const { request, sent } = scripted(
    { status: 200, contentLength: '12', etag: '"one"', body: 'first ', error: reset },
    { status: 503 },
    { status: 206, contentRange: 'bytes 6-11/12', error: reset },
    { status: 206, contentRange: 'bytes 6-11/12', body: 'second' },
  );
  const { entry, waits } = await transferred({ request }, 83, 'first second');
  assert.equal(entry.status, 'ready');
  assert.equal(await readFile(entry.path, 'utf8'), 'first second');
  assert.deepEqual(waits, [1_000, 2_000, 4_000]);
  assert.deepEqual(sent.slice(1).map(({ headers }) => headers), Array(3).fill({ Range: 'bytes=6-', 'If-Range': '"one"' }));
});

test('a connection that stays away fails after a limit, and its waits stay below a minute', async () => {
  const { request, sent } = scripted({ status: 200, contentLength: '12', error: new Error('net::ERR_INTERNET_DISCONNECTED') });
  const { entry, waits } = await transferred({ request }, 84, 'first second');
  assert.equal(entry.status, 'failed');
  assert.equal(entry.failure, 'network_error');
  assert.equal(sent.length, 61);
  assert.equal(Math.max(...waits), 60_000);
});

test('a pause during the wait for the connection ends it and stays', { timeout: 5_000 }, async () => {
  const root = await tempRoot('baander-wait-');
  roots.push(root);
  const { request, sent } = scripted({ status: 503 });
  let waiting: () => void = () => undefined;
  const reached = new Promise<void>((resolve) => { waiting = resolve; });
  const { service } = await makeService('content', {
    root,
    request,
    wait: (_milliseconds, signal) => new Promise((resolve) => {
      signal.addEventListener('abort', () => resolve(), { once: true });
      waiting();
    }),
  });
  await service.startTransfer(requestFor(downloadId(85), 'content'));
  await reached;
  const paused = await service.pauseTransfer(ACCOUNT, downloadId(85));
  assert.equal(paused?.status, 'paused');
  assert.equal(paused?.pauseReason, 'user');
  assert.equal(sent.length, 1, 'no attempt follows the pause');
});

test('a 403 or 410 on resume fails without another attempt, keeps the partial file, and a new URL continues it', async () => {
  for (const status of [403, 410]) {
    const { request, sent } = scripted(
      { status: 200, contentLength: '12', etag: '"one"', body: 'first ', error: new Error('net::ERR_CONNECTION_RESET') },
      { status },
      { status: 206, contentRange: 'bytes 6-11/12', body: 'second' },
    );
    const { service, entry, part, waits } = await transferred({ request }, 86, 'first second');
    assert.equal(entry.status, 'failed');
    assert.equal(entry.failure, 'http_error');
    assert.equal(await readFile(part, 'utf8'), 'first ');
    assert.equal(waits.length, 1, 'only the reset is waited for');

    const url = `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(86)}/file?chain=new&token=new`;
    await service.startTransfer({ ...requestFor(downloadId(86), 'first second'), url });
    await service.waitForIdle(ACCOUNT, downloadId(86));
    const ready = (await service.list(ACCOUNT)).downloads[0];
    assert.equal(ready?.status, 'ready');
    assert.equal(sent.at(-1)?.url, url);
    assert.deepEqual(sent.at(-1)?.headers, { Range: 'bytes=6-', 'If-Range': '"one"' });
    assert.equal(await readFile(ready!.path, 'utf8'), 'first second');
  }
});

test('a complete partial file is only checked, and one that failed the check is fetched again', async () => {
  const root = await tempRoot('baander-complete-');
  roots.push(root);
  const content = 'all bytes are here';
  const first = await transferred({ root, freeBytes: 1 }, 87, content);
  assert.equal(first.entry.pauseReason, 'low_space');

  await writeFile(first.part, content);
  const whole = await makeService(content, { root });
  await whole.service.resumeTransfer(ACCOUNT, downloadId(87));
  await whole.service.waitForIdle(ACCOUNT, downloadId(87));
  assert.equal((await whole.service.list(ACCOUNT)).downloads[0]?.status, 'ready');
  assert.deepEqual(whole.remote.headers, [], 'no byte is requested');

  const damaged = await transferred({ request: scripted({ status: 200, body: 'ALL BYTES ARE HERE' }).request }, 88, content);
  assert.equal(damaged.entry.failure, 'checksum_mismatch');
  const again = await makeService(content, { root: damaged.root });
  await again.service.resumeTransfer(ACCOUNT, downloadId(88));
  await again.service.waitForIdle(ACCOUNT, downloadId(88));
  assert.equal((await again.service.list(ACCOUNT)).downloads[0]?.status, 'ready');
  assert.deepEqual(again.remote.headers, [{}], 'the damaged bytes are not continued');
});

test('a folder that cannot be written fails with its own reason, and a new folder takes the transfer', async () => {
  const root = await tempRoot('baander-folder-error-');
  roots.push(root);
  const { service, folder } = await makeService('content', { root });
  await chmod(folder, 0o500);
  try {
    await service.startTransfer(requestFor(downloadId(89), 'content'));
    await service.waitForIdle(ACCOUNT, downloadId(89));
    const failed = (await service.list(ACCOUNT)).downloads[0];
    assert.equal(failed?.status, 'failed');
    assert.equal(failed?.failure, 'folder_unavailable');

    const other = join(root, 'other');
    await service.setFolder(other);
    await service.startTransfer(requestFor(downloadId(89), 'content'));
    await service.waitForIdle(ACCOUNT, downloadId(89));
    const ready = (await service.list(ACCOUNT)).downloads[0];
    assert.equal(ready?.status, 'ready');
    assert.equal(ready?.path, join(other, 'Resume Film.mp4'));
  } finally {
    await chmod(folder, 0o700);
  }
});

test('two starts of one download at the same time share one transfer and one file', async () => {
  const root = await tempRoot('baander-twice-');
  roots.push(root);
  const { service, remote } = await makeService('content', { root });
  const input = requestFor(downloadId(90), 'content');
  await Promise.all([service.startTransfer(input), service.startTransfer(input)]);
  await service.waitForIdle(ACCOUNT, downloadId(90));
  const { downloads } = await service.list(ACCOUNT);
  assert.deepEqual(downloads.map(({ fileName, status }) => ({ fileName, status })), [{ fileName: 'Resume Film.mp4', status: 'ready' }]);
  assert.equal(remote.headers.length, 1);
});

test('an Original that is not an MP4 keeps its extension and ends ready with the announced tracks', async () => {
  const { entry, service } = await transferred({}, 91, 'EBML bytes of a Matroska file', {
    original: true,
    extension: 'MKV',
    tracks: [{ kind: 'audio' }, { kind: 'audio', language: 'dan', default: false }],
  });
  assert.equal(entry.fileName, 'Resume Film.mkv');
  assert.equal(entry.status, 'ready');
  assert.deepEqual(entry.audioTracks, [
    { language: 'und', label: 'Audio 1', default: true },
    { language: 'dan', label: '', default: false },
  ]);
  assert.equal(service.fileFor(entry.downloadId)?.path, entry.path);

  const unknown = await transferred({}, 92, 'content', { original: true, extension: 'exe' });
  assert.equal(unknown.entry.fileName, 'Resume Film.mp4', 'only a known video extension reaches the disk');
});
