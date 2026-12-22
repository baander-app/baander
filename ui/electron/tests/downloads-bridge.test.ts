import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { mock, test } from 'node:test';

const calls: unknown[][] = [];
let syncReply: unknown = { ok: true, value: 'DeviceIdentity0000001' };
const emitter = new EventEmitter();
const ipcRenderer = Object.assign(emitter, {
  invoke: async (...args: unknown[]) => {
    calls.push(args);
    return 'reply';
  },
  sendSync: (...args: unknown[]) => {
    calls.push(['sendSync', ...args]);
    return syncReply;
  },
});
mock.module('electron', { exports: { ipcRenderer } });
const { downloadsBridge } = await import('../src/preload/bridges/downloads.bridge.ts');

const account = { serverOrigin: 'https://media.baander.app', userId: 'UserPublicIdentity001' };
const request = {
  account,
  downloadId: 'DownloadPublicId00001',
  videoPublicId: 'VideoPublicIdentity01',
  url: 'https://media.baander.app/api/downloads/DownloadPublicId00001/file?chain=c&token=t',
  sha256: 'a'.repeat(64),
  title: 'Film',
  extension: 'mp4',
  original: false,
  sizeBytes: 100,
  tracks: [{ kind: 'audio' as const, language: 'eng', label: 'English', default: true }],
};
const report = {
  videoPublicId: request.videoPublicId,
  titleKind: 'movie' as const,
  titleId: 'MoviePublicIdentity001',
  positionSeconds: 42,
  action: 'pause' as const,
  reportedAt: '2026-12-20T12:00:00Z',
};

test('every download bridge method invokes its channel with the arguments as given', async () => {
  calls.length = 0;
  assert.equal(downloadsBridge.claimDeviceId('legacy-id'), 'DeviceIdentity0000001');
  await downloadsBridge.accounts();
  await downloadsBridge.list(account);
  await downloadsBridge.startTransfer(request);
  await downloadsBridge.pauseTransfer(account, request.downloadId);
  await downloadsBridge.resumeTransfer(account, request.downloadId);
  await downloadsBridge.deleteDownload(account, request.downloadId);
  await downloadsBridge.revealDownload(account, request.downloadId);
  await downloadsBridge.readTracks(account, request.downloadId);
  await downloadsBridge.enqueueProgress(account, report);
  await downloadsBridge.drainProgress(account);
  await downloadsBridge.ackProgress(account, report.videoPublicId, report.reportedAt);
  await downloadsBridge.discardProgress(account, report.videoPublicId, report.reportedAt);
  await downloadsBridge.getFolder();
  await downloadsBridge.setFolder('/home/member/Videos/Baander');

  assert.deepEqual(calls, [
    ['sendSync', 'baander:downloads:claim-device-id', 'legacy-id'],
    ['baander:downloads:accounts'],
    ['baander:downloads:list', account],
    ['baander:downloads:start', request],
    ['baander:downloads:pause', account, request.downloadId],
    ['baander:downloads:resume', account, request.downloadId],
    ['baander:downloads:delete', account, request.downloadId],
    ['baander:downloads:reveal', account, request.downloadId],
    ['baander:downloads:read-tracks', account, request.downloadId],
    ['baander:downloads:progress-enqueue', account, report],
    ['baander:downloads:progress-drain', account],
    ['baander:downloads:progress-ack', account, report.videoPublicId, report.reportedAt],
    ['baander:downloads:progress-discard', account, report.videoPublicId, report.reportedAt],
    ['baander:downloads:get-folder'],
    ['baander:downloads:set-folder', '/home/member/Videos/Baander'],
  ]);
});

test('a failed synchronous device id reply throws in the renderer', () => {
  syncReply = { ok: false, error: 'Unauthorized IPC sender' };
  assert.throws(() => downloadsBridge.claimDeviceId('legacy-id'), /Unauthorized IPC sender/);
  syncReply = { ok: true, value: 'DeviceIdentity0000001' };
});

test('change subscriptions receive changes and remove their IPC listener when unsubscribed', () => {
  const changes: unknown[] = [];
  const unsubscribe = downloadsBridge.onChanged((change) => changes.push(change));
  emitter.emit('baander:downloads:changed', {}, { account, downloadId: 'DownloadPublicId00001', downloads: [] });
  assert.equal(changes.length, 1);
  unsubscribe();
  emitter.emit('baander:downloads:changed', {}, { account, downloadId: null, downloads: [] });
  assert.equal(changes.length, 1);
});
