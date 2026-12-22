import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { readdir, rm, stat } from 'node:fs/promises';
import { join } from 'node:path';
import { afterEach, test } from 'node:test';
import { DeviceIdentity } from '../src/main/services/downloads/DeviceIdentity.ts';
import { DownloadManifest } from '../src/main/services/downloads/DownloadManifest.ts';
import { OfflineProgressQueue } from '../src/main/services/downloads/OfflineProgressQueue.ts';
import { safeFileStem } from '../src/main/services/downloads/paths.ts';
import type { OfflineProgressReport } from '../src/main/services/downloads/types.ts';
import {
  ACCOUNT,
  OTHER_ACCOUNT,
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

test('the device id adopts the renderer legacy id once and survives cleared renderer storage', async () => {
  const root = await tempRoot('baander-device-id-');
  roots.push(root);
  const file = join(root, 'device-id.json');
  const identity = new DeviceIdentity(file);

  assert.equal(identity.claim('legacy-id'), 'legacy-id');
  assert.equal(identity.claim('a-different-renderer-id'), 'legacy-id', 'the main-process id wins after adoption');
  assert.equal(new DeviceIdentity(file).claim('another-renderer'), 'legacy-id', 'it persists across restarts');

  const fresh = new DeviceIdentity(join(root, 'fresh.json'));
  const generated = fresh.claim();
  assert.match(generated, /^[0-9a-f-]{36}$/);
  assert.equal(fresh.claim('ignored-after-generation'), generated);
  assert.equal(new DeviceIdentity(join(root, 'invalid.json')).claim('../escape').length, 36);
});

test('download manifests and progress queues stay apart per account on the same server', async () => {
  const root = await tempRoot('baander-manifest-');
  roots.push(root);
  const manifest = new DownloadManifest(join(root, 'state.json'), join(root, 'files'));
  const queue = new OfflineProgressQueue(manifest);
  const report = (video: string, reportedAt: string, positionSeconds: number): OfflineProgressReport => ({
    videoPublicId: video,
    titleKind: 'movie',
    titleId: `TitlePublicIdentity${video.slice(-3)}`,
    positionSeconds,
    action: 'pause',
    reportedAt,
  });

  const first = report('VideoPublicIdentity001', '2026-12-19T10:00:00Z', 10);
  const newer = report('VideoPublicIdentity001', '2026-12-19T11:00:00Z', 20);
  const second = report('VideoPublicIdentity002', '2026-12-19T10:30:00Z', 30);
  assert.deepEqual(queue.enqueue(ACCOUNT, second), [second]);
  assert.deepEqual(queue.enqueue(ACCOUNT, newer), [second, newer]);
  assert.deepEqual(queue.enqueue(ACCOUNT, first), [second, newer], 'an older observation does not replace the latest');
  assert.deepEqual(queue.enqueue(OTHER_ACCOUNT, first), [first]);

  assert.deepEqual(queue.drain(ACCOUNT), [second, newer]);
  assert.deepEqual(queue.drain(OTHER_ACCOUNT), [first]);
  queue.ack(ACCOUNT, newer.videoPublicId, newer.reportedAt);
  assert.deepEqual(queue.drain(ACCOUNT), [second]);
  queue.ack(ACCOUNT, second.videoPublicId, 'wrong-instant');
  assert.deepEqual(queue.drain(ACCOUNT), [second], 'an ack for another observation keeps it');
  queue.discard(ACCOUNT, second.videoPublicId);
  assert.deepEqual(queue.drain(ACCOUNT), []);
  assert.deepEqual(queue.drain(OTHER_ACCOUNT), [first]);

  const reloaded = new OfflineProgressQueue(new DownloadManifest(join(root, 'state.json'), join(root, 'files')));
  assert.deepEqual(reloaded.drain(OTHER_ACCOUNT), [first], 'queued progress persists across restarts');
});

test('titles produce safe names inside the downloads folder and duplicates get a numeric suffix', async () => {
  const root = await tempRoot('baander-names-');
  roots.push(root);
  const content = Buffer.from('a small prepared film');
  const { service, folder, userData } = await makeService(content, { root });
  const titles = ['Face/Off (1997)', '../../escape', 'CON', 'Face/Off (1997)'];
  const entries = [];
  for (let index = 0; index < titles.length; index += 1) {
    const title = titles[index] as string;
    const entry = await service.startTransfer({
      account: ACCOUNT,
      downloadId: downloadId(index + 10),
      videoPublicId: videoId(index + 1),
      url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(index + 10)}/file`,
      sha256: sha256(content),
      title,
      extension: 'mp4',
    });
    await service.waitForIdle(ACCOUNT, entry.downloadId);
    const finished = (await service.list(ACCOUNT)).downloads.find((item) => item.downloadId === entry.downloadId);
    assert.ok(finished);
    assert.equal(finished.status, 'ready', title);
    assert.equal(finished.folder, folder);
    assert.equal(finished.path.startsWith(`${folder}/`), true, `${finished.path} stays inside ${folder}`);
    assert.equal(existsSync(finished.path), true);
    entries.push(finished);
  }

  const names = entries.map((entry) => entry.fileName);
  assert.equal(names[0], 'Face Off (1997).mp4');
  assert.equal(names[0], 'Face Off (1997).mp4');
  assert.equal(names[1], 'escape.mp4', '../../escape loses its path and separators');
  assert.notEqual(names[2], 'CON.mp4', 'a reserved device name is not used');
  assert.equal(names[3], 'Face Off (1997) (2).mp4');
  assert.equal(new Set(names).size, names.length);

  const reloaded = await makeService(content, { root });
  const listed = await reloaded.service.list(ACCOUNT);
  assert.equal(listed.downloads.length, 4, `state persisted in ${userData}`);
  assert.equal(listed.downloads.every((entry) => entry.status === 'ready'), true);
});

test('changing the downloads folder leaves old files in place and sends new downloads to the new folder', async () => {
  const root = await tempRoot('baander-folder-');
  roots.push(root);
  const content = Buffer.from('first film content');
  const { service, folder, revealed } = await makeService(content, { root });
  const first = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(20),
    videoPublicId: videoId(2),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(20)}/file`,
    sha256: sha256(content),
    title: 'Old Film',
    extension: 'mp4',
  });
  await service.waitForIdle(ACCOUNT, first.downloadId);
  const oldPath = join(folder, 'Old Film.mp4');
  assert.equal(existsSync(oldPath), true);

  const newFolder = join(root, 'other-videos');
  assert.equal(await service.setFolder(newFolder), newFolder);
  assert.equal(await service.getFolder(), newFolder);
  await assert.rejects(service.setFolder('relative/folder'), /invalid downloads folder/i);

  const second = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(21),
    videoPublicId: videoId(3),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(21)}/file`,
    sha256: sha256(content),
    title: 'New Film',
    extension: 'mp4',
  });
  await service.waitForIdle(ACCOUNT, second.downloadId);
  const entries = (await service.list(ACCOUNT)).downloads;
  const oldEntry = entries.find((entry) => entry.downloadId === first.downloadId);
  const newEntry = entries.find((entry) => entry.downloadId === second.downloadId);
  assert.ok(oldEntry && newEntry);
  assert.equal(oldEntry.folder, folder);
  assert.equal(oldEntry.path, oldPath);
  assert.equal(existsSync(oldEntry.path), true, 'the old file stays playable');
  assert.equal(newEntry.folder, newFolder);
  assert.equal(newEntry.path, join(newFolder, 'New Film.mp4'));
  assert.equal(service.fileFor(first.downloadId)?.path, oldPath);
  assert.equal(service.fileFor(second.downloadId)?.path, join(newFolder, 'New Film.mp4'));
  const listed = await service.list(ACCOUNT);
  assert.equal(service.getFolder(), newFolder);
  assert.equal(listed.folderTotalBytes, content.length * 2);
  assert.ok(listed.freeBytes !== null && listed.freeBytes > content.length);
  assert.equal(await service.revealDownload(ACCOUNT, first.downloadId), true);
  assert.deepEqual(revealed, [oldPath]);
});

test('deleting a download removes its files and manifest entry, and a deleted file shows as missing', async () => {
  const root = await tempRoot('baander-delete-');
  roots.push(root);
  const content = Buffer.from('deletable film');
  const { service, folder } = await makeService(content, { root });
  const entry = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(30),
    videoPublicId: videoId(4),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(30)}/file`,
    sha256: sha256(content),
    title: 'Gone Film',
    extension: 'mp4',
  });
  await service.waitForIdle(ACCOUNT, entry.downloadId);
  const path = join(folder, 'Gone Film.mp4');
  await rm(path);
  const missing = await service.list(ACCOUNT);
  assert.equal(missing.downloads[0]?.status, 'missing');
  assert.equal(service.fileFor(entry.downloadId), undefined);
  assert.equal(await service.revealDownload(ACCOUNT, entry.downloadId), false);

  const again = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(31),
    videoPublicId: videoId(5),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(31)}/file`,
    sha256: sha256(content),
    title: 'Remove Film',
    extension: 'mp4',
  });
  await service.waitForIdle(ACCOUNT, again.downloadId);
  const removePath = join(folder, 'Remove Film.mp4');
  assert.equal(existsSync(removePath), true);
  assert.equal(await service.deleteDownload(ACCOUNT, again.downloadId), true);
  assert.equal(existsSync(removePath), false);
  assert.equal(service.fileFor(again.downloadId), undefined);
  assert.equal((await service.list(ACCOUNT)).downloads.some((item) => item.downloadId === again.downloadId), false);
});

test('download transfer validation rejects bad ids, URLs, hashes, extensions and titles before touching disk', async () => {
  const root = await tempRoot('baander-invalid-');
  roots.push(root);
  const { service, folder } = await makeService(Buffer.from('bytes'), { root });
  const base = {
    account: ACCOUNT,
    downloadId: downloadId(40),
    videoPublicId: videoId(6),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(40)}/file`,
    sha256: sha256('bytes'),
    title: 'Valid',
    extension: 'mp4',
  };
  for (const [field, value] of [
    ['downloadId', '../escape'],
    ['videoPublicId', ''],
    ['url', 'https://evil.example/file'],
    ['sha256', 'not-a-hash'],
    ['extension', 'exe'],
    ['title', ''],
    ['account', { serverOrigin: 'file:///tmp', userId: 'UserPublicIdentity001' }],
    ['titleKind', 'season'],
  ] as const) {
    await assert.rejects(service.startTransfer({ ...base, [field]: value }), /invalid/i, field);
  }
  await assert.rejects(service.startTransfer({ ...base, extension: 'mkv', original: false }), /invalid download extension/i);
  assert.deepEqual(await readdir(folder), [], 'no file was written');
  assert.equal(safeFileStem('  ...  '), 'download');
});

test('two accounts on one server have separate manifests in the shared folder', async () => {
  const root = await tempRoot('baander-accounts-');
  roots.push(root);
  const content = Buffer.from('same bytes for two accounts');
  const { service } = await makeService(content, { root });
  const first = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(50),
    videoPublicId: videoId(7),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(50)}/file`,
    sha256: sha256(content),
    title: 'Shared Title',
    extension: 'mp4',
  });
  const second = await service.startTransfer({
    account: OTHER_ACCOUNT,
    downloadId: downloadId(51),
    videoPublicId: videoId(8),
    url: `${OTHER_ACCOUNT.serverOrigin}/api/downloads/${downloadId(51)}/file`,
    sha256: sha256(content),
    title: 'Shared Title',
    extension: 'mp4',
  });
  await Promise.all([
    service.waitForIdle(ACCOUNT, first.downloadId),
    service.waitForIdle(OTHER_ACCOUNT, second.downloadId),
  ]);
  const firstList = await service.list(ACCOUNT);
  const secondList = await service.list(OTHER_ACCOUNT);
  assert.deepEqual(firstList.downloads.map((entry) => entry.downloadId), [downloadId(50)]);
  assert.deepEqual(secondList.downloads.map((entry) => entry.downloadId), [downloadId(51)]);
  assert.notEqual(firstList.downloads[0]?.path, secondList.downloads[0]?.path);
  assert.equal((await stat(firstList.downloads[0]!.path)).size, content.length);
  assert.deepEqual(service.accounts(), [ACCOUNT, OTHER_ACCOUNT].sort((left, right) => left.userId.localeCompare(right.userId)));
});

test('offline title metadata travels with the manifest entry for progress replay', async () => {
  const root = await tempRoot('baander-title-meta-');
  roots.push(root);
  const content = Buffer.from('episode bytes');
  const { service } = await makeService(content, { root });
  const started = await service.startTransfer({
    account: ACCOUNT,
    downloadId: downloadId(52),
    videoPublicId: videoId(9),
    titleKind: 'episode',
    titleId: 'EpisodePublicId00001',
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(52)}/file`,
    sha256: sha256(content),
    title: 'Pilot',
    extension: 'mp4',
  });
  await service.waitForIdle(ACCOUNT, started.downloadId);
  const ready = (await service.list(ACCOUNT)).downloads.find((entry) => entry.downloadId === started.downloadId);
  assert.equal(ready?.titleKind, 'episode');
  assert.equal(ready?.titleId, 'EpisodePublicId00001');
  assert.deepEqual((await service.accounts()).map((account) => account.userId), [ACCOUNT.userId]);
});
