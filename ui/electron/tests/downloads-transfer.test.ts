import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { basename, join } from 'node:path';
import { promisify } from 'node:util';
import { afterEach, test } from 'node:test';
import { Mp4TrackReader } from '../src/main/services/downloads/Mp4TrackReader.ts';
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

test('the MP4 track reader yields WebVTT cues, chapter times and labelled audio tracks', async () => {
  const root = await mkdtemp(join(tmpdir(), 'baander-mp4-tracks-'));
  roots.push(root);
  const fixture = await makeMp4Fixture(root);
  const result = await new Mp4TrackReader().read(fixture, [
    { kind: 'audio', language: 'eng', label: 'English stereo', default: true },
    { kind: 'audio', language: 'dan', label: 'Dansk stereo' },
    { kind: 'subtitle', language: 'eng', label: 'English subtitles', default: true },
  ]);

  assert.deepEqual(result.audioTracks, [
    { language: 'eng', label: 'English stereo', default: true },
    { language: 'dan', label: 'Dansk stereo', default: false },
  ]);
  assert.equal(result.subtitleTracks.length, 1);
  assert.equal(result.subtitleTracks[0]?.language, 'eng');
  assert.equal(result.subtitleTracks[0]?.label, 'English subtitles');
  assert.match(result.subtitleTracks[0]?.cues ?? '', /^WEBVTT\n\n/);
  assert.match(result.subtitleTracks[0]?.cues ?? '', /00:00:00\.200 --> 00:00:00\.800\nFirst cue/);
  assert.match(result.subtitleTracks[0]?.cues ?? '', /00:00:01\.000 --> 00:00:01\.800\nSecond cue/);
  assert.deepEqual(result.chapters.map(({ title, start, end }) => ({ title, start, end })), [
    { title: 'Opening', start: 0, end: 1 },
    { title: 'Heist', start: 1, end: 2 },
  ]);

  const serviceRoot = await tempRoot('baander-mp4-service-');
  roots.push(serviceRoot);
  const bytes = await readFile(fixture);
  const { service } = await makeService(bytes, { root: serviceRoot });
  const trackHints = [
    { kind: 'audio' as const, language: 'eng', label: 'English', default: true },
    { kind: 'audio' as const, language: 'dan', label: 'Dansk' },
    { kind: 'subtitle' as const, language: 'eng', label: 'English', default: true },
  ];
  const started = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(70),
    videoPublicId: videoId(11),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(70)}/file`,
    sha256: sha256(bytes),
    title: 'Tracks Film',
    extension: 'mp4',
    tracks: trackHints,
  });
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await service.list(ACCOUNT)).downloads[0];
  assert.ok(ready);
  assert.equal(ready.status, 'ready');
  assert.equal(ready.chapters.length, 2);
  assert.equal(ready.subtitleTracks[0]?.cues.includes('First cue'), true);
  const media = service.readTracks(ACCOUNT, started.downloadId);
  assert.equal(media?.url, `baander-media://download/${downloadId(70)}`);
  assert.equal(media?.audioTracks.length, 2);
  assert.equal(service.fileFor(started.downloadId)?.path, ready.path);
});

async function makeMp4Fixture(root: string): Promise<string> {
  const chapters = join(root, 'chapters.ffmeta');
  const subtitles = join(root, 'sub.en.vtt');
  const output = join(root, 'tracks.mp4');
  await writeFile(chapters, [
    ';FFMETADATA1',
    '[CHAPTER]',
    'TIMEBASE=1/1000',
    'START=0',
    'END=1000',
    'title=Opening',
    '[CHAPTER]',
    'TIMEBASE=1/1000',
    'START=1000',
    'END=2000',
    'title=Heist',
    '',
  ].join('\n'));
  await writeFile(subtitles, [
    'WEBVTT',
    '',
    '00:00:00.200 --> 00:00:00.800',
    'First cue',
    '',
    '00:00:01.000 --> 00:00:01.800',
    'Second cue',
    '',
  ].join('\n'));
  const { stdout } = await promisify(execFile)('ffmpeg', [
    '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
    '-f', 'lavfi', '-i', 'testsrc2=s=160x90:r=24:d=2',
    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=2',
    '-f', 'lavfi', '-i', 'sine=frequency=2000:sample_rate=48000:duration=2',
    '-i', subtitles, '-i', chapters,
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:s', '-map_chapters', '4',
    '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-ac', '2', '-c:s', 'mov_text',
    '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=dan',
    '-metadata:s:s:0', 'language=eng',
    output,
  ]);
  assert.equal(stdout, '');
  return output;
}
