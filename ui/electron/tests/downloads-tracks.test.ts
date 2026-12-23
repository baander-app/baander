import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { open, readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { after, before, test } from 'node:test';
import { promisify } from 'node:util';
import { Mp4TrackReader } from '../src/main/services/downloads/Mp4TrackReader.ts';
import { ACCOUNT, downloadId, makeService, removeRoot, sha256, tempRoot, videoId } from './downloads-test-helpers.ts';

const CUES = 'WEBVTT\n\n00:00:00.200 --> 00:00:00.800\nFirst cue\n\n00:00:01.000 --> 00:00:01.800\nTom & Jerry: 1 &lt; 2\n\n';
const CHAPTERS = [
  { title: 'Opening', start: 0, end: 1 },
  { title: 'Heist', start: 1, end: 2 },
];
let root: string;
let film: string;

before(async () => {
  root = await tempRoot('baander-tracks-');
  film = await makeFilm();
});
after(() => removeRoot(root));

/** Laid out as the server writes a download: the index first, a cover, and titles on some tracks. */
async function makeFilm(): Promise<string> {
  const inputs = { cues: join(root, 'cues.vtt'), chapters: join(root, 'chapters.txt'), cover: join(root, 'cover.png') };
  await writeFile(inputs.cues, CUES);
  await writeFile(inputs.chapters, [
    ';FFMETADATA1',
    '[CHAPTER]', 'TIMEBASE=1/1000', 'START=0', 'END=1000', 'title=Opening',
    '[CHAPTER]', 'TIMEBASE=1/1000', 'START=1000', 'END=2000', 'title=Heist',
    '',
  ].join('\n'));
  const output = join(root, 'film.mp4');
  const ffmpeg = (...args: string[]) => promisify(execFile)('ffmpeg', ['-nostdin', '-loglevel', 'error', '-y', ...args]);
  await ffmpeg('-f', 'lavfi', '-i', 'color=red:s=32x32', '-frames:v', '1', inputs.cover);
  await ffmpeg(
    '-f', 'lavfi', '-i', 'testsrc2=s=160x90:r=24:d=2',
    '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2',
    '-f', 'lavfi', '-i', 'sine=frequency=880:duration=2',
    '-i', inputs.cues, '-i', inputs.chapters, '-i', inputs.cover,
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:s', '-map', '3:s', '-map', '5:v', '-map_chapters', '4',
    '-c:v:0', 'libx264', '-pix_fmt:v:0', 'yuv420p', '-c:a', 'aac', '-c:s', 'mov_text',
    '-c:v:1', 'copy', '-disposition:v:1', 'attached_pic',
    '-metadata:s:a:0', 'language=eng', '-metadata:s:a:0', 'title=Commentary', '-disposition:a:0', '0',
    '-metadata:s:a:1', 'language=dan', '-disposition:a:1', 'default',
    '-metadata:s:s:0', 'language=eng', '-metadata:s:s:1', 'language=dan', '-metadata:s:s:1', 'title=Tekster',
    '-movflags', '+faststart',
    output,
  );
  return output;
}

/** The byte offset of the box at the path, which starts with its 32-bit size and its type. */
function boxAt(data: Buffer, ...path: string[]): number {
  let start = 0;
  let end = data.length;
  let found = -1;
  for (const type of path) {
    for (found = start; data.toString('latin1', found + 4, found + 8) !== type; found += data.readUInt32BE(found)) {
      assert.ok(found < end, `no ${type} box`);
    }
    start = found + 8;
    end = found + data.readUInt32BE(found);
  }
  return found;
}

test('the reader takes track names, languages, cues and chapters from the file', async () => {
  const tracks = await new Mp4TrackReader().read(film, [
    { kind: 'audio', language: 'fra', label: 'Announced', default: true },
    { kind: 'audio', label: 'Dansk stereo' },
  ]);
  assert.deepEqual(tracks.audioTracks, [
    { language: 'eng', label: 'Commentary', default: false },
    { language: 'dan', label: 'Dansk stereo', default: true },
  ]);
  assert.deepEqual(tracks.subtitleTracks.map(({ cues: _cues, ...track }) => track), [
    { language: 'eng', label: '', default: true },
    { language: 'dan', label: 'Tekster', default: false },
  ]);
  for (const { cues } of tracks.subtitleTracks) {
    assert.equal(cues, [
      'WEBVTT', '',
      '00:00:00.200 --> 00:00:00.800', 'First cue', '',
      '00:00:01.000 --> 00:00:01.800', 'Tom &amp; Jerry: 1 &lt; 2', '',
    ].join('\n'));
  }
  assert.deepEqual(tracks.chapters, CHAPTERS);
});

test('a finished transfer stores the file’s tracks and answers them for the player', async () => {
  const bytes = await readFile(film);
  const { service } = await makeService(bytes, { root: join(root, 'service') });
  const id = downloadId(70);
  await service.startTransfer({
    account: ACCOUNT,
    downloadId: id,
    videoPublicId: videoId(11),
    url: `${ACCOUNT.serverOrigin}/api/downloads/${id}/file`,
    sha256: sha256(bytes),
    title: 'Tracks Film',
    tracks: [{ kind: 'audio', default: true }, { kind: 'audio', default: false }],
  });
  await service.waitForIdle(ACCOUNT, id);
  const media = service.readTracks(ACCOUNT, id);
  assert.equal(media?.url, `baander-media://download/${id}`);
  assert.deepEqual(media?.audioTracks.map(({ language }) => language), ['eng', 'dan']);
  assert.match(media?.subtitleTracks[0]?.cues ?? '', /First cue/);
  assert.deepEqual(media?.chapters, CHAPTERS);
});

test('a file over 2 GiB is read by position, with little memory and time', async () => {
  const bytes = await readFile(film);
  const mdat = boxAt(bytes, 'mdat');
  const large = join(root, 'large.mp4');
  const size = 3 * 1024 ** 3;
  const file = await open(large, 'w');
  try {
    // The media box grows over a hole, so the file takes no space and only its text samples have bytes.
    bytes.writeUInt32BE(size - mdat, mdat);
    await file.write(bytes);
    await file.truncate(size);
  } finally {
    await file.close();
  }

  const before = process.memoryUsage();
  const started = performance.now();
  const tracks = await new Mp4TrackReader().read(large);
  const elapsed = performance.now() - started;
  const after = process.memoryUsage();
  assert.match(tracks.subtitleTracks[0]?.cues ?? '', /First cue/);
  assert.deepEqual(tracks.chapters, CHAPTERS);
  const grown = after.arrayBuffers + after.heapUsed - before.arrayBuffers - before.heapUsed;
  assert.ok(grown < 32 * 1024 ** 2, `${grown} bytes were taken`);
  assert.ok(elapsed < 2_000, `${elapsed} ms were taken`);
});

test('a damaged or hostile index is refused before it sizes a loop or an allocation', { timeout: 10_000 }, async () => {
  const bytes = await readFile(film);
  const reader = new Mp4TrackReader();
  const variant = async (name: string, change: (data: Buffer) => Buffer | void) => {
    const data = Buffer.from(bytes);
    const path = join(root, `${name}.mp4`);
    await writeFile(path, change(data) ?? data);
    return path;
  };
  /** The first subtitle track is the fourth of the file. */
  const subtitleTable = (data: Buffer, type: string) => {
    const moov = boxAt(data, 'moov');
    let trak = boxAt(data, 'moov', 'trak');
    for (let index = 0; index < 3; index += 1) trak += data.readUInt32BE(trak);
    assert.ok(trak > moov);
    return trak + boxAt(data.subarray(trak, trak + data.readUInt32BE(trak)), 'trak', 'mdia', 'minf', 'stbl', type);
  };

  await assert.rejects(reader.read(await variant('text', () => Buffer.from('EBML bytes of a Matroska file'))), /not an MP4/);
  await assert.rejects(reader.read(await variant('short', () => Buffer.from('ftyp'))), /ends early/);
  await assert.rejects(reader.read(await variant('no-index', (data) => data.subarray(0, 32))), /no index/);
  await assert.rejects(reader.read(await variant('sample-count', (data) => {
    const stsz = subtitleTable(data, 'stsz');
    data.writeUInt32BE(1, stsz + 12);
    data.writeUInt32BE(0xffffffff, stsz + 16);
  })), /too many text samples/);
  await assert.rejects(reader.read(await variant('sample-size', (data) => {
    data.writeUInt32BE(0x7fffffff, subtitleTable(data, 'stsz') + 12);
  })), /too much text/);
  await assert.rejects(reader.read(await variant('table', (data) => {
    data.writeUInt32BE(0xffffffff, subtitleTable(data, 'stts') + 12);
  })), /damaged table/);
  await assert.rejects(reader.read(await variant('box', (data) => {
    data.writeUInt32BE(4, subtitleTable(data, 'stsz'));
  })), /damaged box/);

  const huge = await variant('huge-index', (data) => {
    data.writeUInt32BE(65 * 1024 ** 2, boxAt(data, 'moov'));
  });
  const file = await open(huge, 'r+');
  await file.truncate(80 * 1024 ** 2);
  await file.close();
  await assert.rejects(reader.read(huge), /index is too large/);
});
