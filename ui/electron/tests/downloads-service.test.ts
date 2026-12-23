import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { chmod, readFile, readdir, rename, rm, stat, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { afterEach, test } from 'node:test';
import { DeviceIdentity } from '../src/main/services/downloads/DeviceIdentity.ts';
import { DownloadManifest } from '../src/main/services/downloads/DownloadManifest.ts';
import { OfflineProgressQueue } from '../src/main/services/downloads/OfflineProgressQueue.ts';
import { safeFileStem } from '../src/main/services/downloads/paths.ts';
import type { DownloadChange, OfflineProgressReport } from '../src/main/services/downloads/types.ts';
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
    ['url', 'https://other.baander.app/file'],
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

/** A finished download of `content` with the title metadata an offline report needs. */
async function stored(root: string, content = 'stored film') {
  const fixture = await makeService(content, { root });
  const input = {
    account: ACCOUNT,
    downloadId: downloadId(60),
    videoPublicId: videoId(10),
    titleKind: 'movie' as const,
    titleId: 'MoviePublicIdentity01',
    url: `${ACCOUNT.serverOrigin}/api/downloads/${downloadId(60)}/file`,
    sha256: sha256(content),
    title: 'Stored Film',
  };
  await fixture.service.startTransfer(input);
  await fixture.service.waitForIdle(ACCOUNT, input.downloadId);
  return { ...fixture, input, path: join(fixture.folder, 'Stored Film.mp4') };
}

test('a delete is announced with the remaining downloads', async () => {
  const root = await tempRoot('baander-delete-change-');
  roots.push(root);
  const { service, input } = await stored(root);
  const changes: DownloadChange[] = [];
  service.onChange((change) => changes.push(change));
  assert.equal(await service.deleteDownload(ACCOUNT, input.downloadId), true);
  assert.deepEqual(changes, [{ account: ACCOUNT, downloadId: input.downloadId, downloads: [] }]);
});

test('a file that cannot be deleted keeps its entry, and the delete is refused', async () => {
  const root = await tempRoot('baander-delete-error-');
  roots.push(root);
  const { service, folder, input, path } = await stored(root);
  await chmod(folder, 0o500);
  try {
    await assert.rejects(service.deleteDownload(ACCOUNT, input.downloadId), /EACCES/);
  } finally {
    await chmod(folder, 0o700);
  }
  assert.equal(existsSync(path), true);
  assert.equal((await service.list(ACCOUNT)).downloads[0]?.status, 'ready');
});

test('a missing file that comes back is ready again, for the list and for a new start', async () => {
  const root = await tempRoot('baander-returned-');
  roots.push(root);
  const { service, remote, input, path } = await stored(root);
  const away = `${path}.away`;
  const status = async () => (await service.list(ACCOUNT)).downloads[0]?.status;

  await rename(path, away);
  assert.equal(await status(), 'missing');
  await writeFile(path, 'another file');
  assert.equal(await status(), 'missing', 'a file of another size is not the download');
  await rename(away, path);
  assert.equal(await status(), 'ready');

  await rename(path, away);
  assert.equal(await status(), 'missing');
  await rename(away, path);
  assert.equal((await service.startTransfer(input)).status, 'ready');
  assert.equal(remote.headers.length, 1, 'the file is not fetched again');
});

test('fetching a missing file again keeps its title, its viewing position and its place in the list', async () => {
  const root = await tempRoot('baander-refetch-');
  roots.push(root);
  const { service, input, path } = await stored(root);
  service.enqueueProgress(ACCOUNT, {
    videoPublicId: input.videoPublicId,
    titleKind: 'movie',
    titleId: input.titleId,
    positionSeconds: 2_400,
    action: 'pause',
    reportedAt: '2026-12-20T12:00:00Z',
  });
  await rm(path);
  assert.equal((await service.list(ACCOUNT)).downloads[0]?.status, 'missing');
  const { titleKind: _kind, titleId: _id, ...untitled } = input;
  await service.startTransfer(untitled);
  await service.waitForIdle(ACCOUNT, input.downloadId);
  const entry = (await service.list(ACCOUNT)).downloads[0];
  assert.equal(entry?.status, 'ready');
  assert.equal(entry?.path, path);
  assert.equal(entry?.titleKind, 'movie');
  assert.equal(entry?.titleId, input.titleId);
  assert.equal(service.readTracks(ACCOUNT, input.downloadId)?.resumePosition, 2_400);
});

test('the offline position outlives the replay, and watching to the end clears it', async () => {
  const root = await tempRoot('baander-position-');
  roots.push(root);
  const { service, input } = await stored(root);
  const position = () => service.readTracks(ACCOUNT, input.downloadId)?.resumePosition;
  const report = (positionSeconds: number, action: 'pause' | 'end', reportedAt: string): OfflineProgressReport => ({
    videoPublicId: input.videoPublicId,
    titleKind: 'movie',
    titleId: input.titleId,
    positionSeconds,
    action,
    reportedAt,
  });
  assert.equal(position(), null);
  service.enqueueProgress(ACCOUNT, report(2_400, 'pause', '2026-12-20T12:00:00Z'));
  service.ackProgress(ACCOUNT, input.videoPublicId, '2026-12-20T12:00:00Z');
  assert.deepEqual(service.drainProgress(ACCOUNT), []);
  assert.equal(position(), 2_400);
  service.enqueueProgress(ACCOUNT, report(7_200, 'end', '2026-12-20T14:00:00Z'));
  assert.equal(position(), null);
});

test('a damaged manifest is put aside, and the last good version takes its place', async () => {
  const root = await tempRoot('baander-damaged-');
  roots.push(root);
  const { service, userData, input } = await stored(root);
  await service.setFolder(join(root, 'other'));
  const state = join(userData, 'downloads', 'state.json');
  await writeFile(state, '{"version": 1, "scopes": {"https://media.baa');

  const restarted = await makeService('stored film', { root });
  assert.equal((await restarted.service.list(ACCOUNT)).downloads[0]?.downloadId, input.downloadId);
  await restarted.service.setFolder(join(root, 'third'));
  const names = await readdir(join(userData, 'downloads'));
  const aside = names.filter((name) => name.startsWith('state.json.damaged-'));
  assert.equal(aside.length, 1);
  assert.match(await readFile(join(userData, 'downloads', aside[0]!), 'utf8'), /media\.baa$/, 'the damaged file is not overwritten');

  const last = await makeService('stored film', { root });
  assert.equal(last.service.getFolder(), join(root, 'third'));
  assert.equal((await last.service.list(ACCOUNT)).downloads.length, 1);
});

test('a manifest lost between its two renames continues from the version before', async () => {
  const root = await tempRoot('baander-lost-');
  roots.push(root);
  const { service, userData } = await stored(root);
  await service.setFolder(join(root, 'other'));
  await rm(join(userData, 'downloads', 'state.json'));
  const restarted = await makeService('stored film', { root });
  assert.equal((await restarted.service.list(ACCOUNT)).downloads[0]?.status, 'ready');
});
