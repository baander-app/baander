import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { rm, stat } from 'node:fs/promises';
import { join } from 'node:path';
import { Readable } from 'node:stream';
import { mock, test } from 'node:test';
import { ACCOUNT, downloadId, makeService, sha256, tempRoot, videoId } from './downloads-test-helpers.ts';

/** Electron's request: an abort cancels the loader and destroys the response without an error. */
class NetRequest extends EventEmitter {
  aborted = false;
  headers: Record<string, string> = {};
  response: (Readable & { statusCode?: number; headers?: Record<string, string> }) | null = null;

  setHeader(name: string, value: string): void {
    this.headers[name] = value;
  }

  end(): void {}

  respond(response: Readable, headers: Record<string, string> = {}): void {
    this.response = Object.assign(response, { statusCode: 200, headers });
    this.emit('response', this.response);
  }

  abort(): void {
    this.aborted = true;
    this.response?.destroy();
  }
}

const requests: NetRequest[] = [];
let onRequest: (request: NetRequest) => void = () => undefined;
mock.module('electron', {
  exports: {
    net: {
      request: () => {
        const request = new NetRequest();
        requests.push(request);
        setImmediate(() => onRequest(request));
        return request;
      },
    },
  },
});
const { electronNetRequest } = await import('../src/main/services/downloads/httpRequest.ts');

const URL = 'https://media.baander.app/api/downloads/DownloadPublicId00001/file';
const open = (signal: AbortSignal) => electronNetRequest(URL, { method: 'GET', headers: {}, signal });

const settled = () => new Promise((resolve) => setImmediate(resolve));

async function drained(body: AsyncIterable<Uint8Array>): Promise<string> {
  const chunks: Uint8Array[] = [];
  for await (const chunk of body) chunks.push(chunk);
  return Buffer.concat(chunks).toString();
}

test('a response that is destroyed without an error ends the wait for the next chunk', { timeout: 5_000 }, async () => {
  const stream = new Readable({ read() {} });
  onRequest = (request) => request.respond(stream);
  const { body } = await open(new AbortController().signal);
  stream.push('first');
  const iterator = body[Symbol.asyncIterator]();
  assert.equal(Buffer.from((await iterator.next()).value as Uint8Array).toString(), 'first');

  const waiting = iterator.next();
  stream.destroy();
  await assert.rejects(waiting, /premature close/i);
});

test('an abort ends the wait for the next chunk and cancels the request', { timeout: 5_000 }, async () => {
  const stream = new Readable({ read() {} });
  onRequest = (request) => request.respond(stream);
  const controller = new AbortController();
  const { body } = await open(controller.signal);
  const waiting = body[Symbol.asyncIterator]().next();
  controller.abort();
  await assert.rejects(waiting, { name: 'AbortError' });
  assert.equal(requests.at(-1)?.aborted, true);
});

test('a consumer that waits holds the network back', async () => {
  const chunk = Buffer.alloc(64 * 1024, 'x');
  const total = 1024;
  let produced = 0;
  const stream = new Readable({
    read() {
      produced += 1;
      this.push(produced > total ? null : chunk);
    },
  });
  onRequest = (request) => request.respond(stream);
  const { body } = await open(new AbortController().signal);
  let received = 0;
  for await (const part of body) {
    received += part.length;
    if (received === chunk.length * 3) {
      for (let turn = 0; turn < 200; turn += 1) await settled();
      assert.ok(produced < 16, `${produced} chunks were read ahead of a waiting consumer`);
    }
  }
  assert.equal(received, chunk.length * total);
});

test('a response that fails before its body is read reports the error to the reader', async () => {
  const stream = new Readable({ read() {} });
  onRequest = (request) => {
    request.respond(stream);
    stream.destroy(new Error('net::ERR_CONNECTION_RESET'));
  };
  const { body } = await open(new AbortController().signal);
  await settled();
  await assert.rejects(drained(body), /ERR_CONNECTION_RESET/);
});

test('pausing and deleting a transfer on the shipped transport settle while the network is silent', { timeout: 5_000 }, async () => {
  const root = await tempRoot('baander-net-');
  try {
    const { service, folder } = await makeService('', { root, request: electronNetRequest });
    onRequest = (request) => {
      const stream = new Readable({ read() {} });
      request.respond(stream, { 'content-length': '100' });
      stream.push('some bytes');
    };
    const input = {
      account: ACCOUNT,
      downloadId: downloadId(1),
      videoPublicId: videoId(1),
      url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(1)}/file`,
      sha256: sha256('never finished'),
      title: 'Silent Film',
    };
    /** The first bytes are on the disk, and the transfer waits for the next ones. */
    const arrived = async () => {
      while ((await stat(join(folder, 'Silent Film.mp4.part')).catch(() => null))?.size !== 10) await settled();
      for (let turn = 0; turn < 10; turn += 1) await settled();
    };
    await service.startTransfer(input);
    await arrived();
    const paused = await service.pauseTransfer(ACCOUNT, input.downloadId);
    assert.equal(paused?.status, 'paused');
    assert.equal(paused?.pauseReason, 'user');

    await rm(join(folder, 'Silent Film.mp4.part'));
    await service.resumeTransfer(ACCOUNT, input.downloadId);
    await arrived();
    assert.equal(await service.deleteDownload(ACCOUNT, input.downloadId), true);
    assert.deepEqual((await service.list(ACCOUNT)).downloads, []);
  } finally {
    await rm(root, { recursive: true, force: true });
  }
});
