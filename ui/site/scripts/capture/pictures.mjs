// Where the site's pictures and their record live, and how one is written: the names and widths of
// its files, their encoding, and the contact sheet of a run. The capture scripts share it.
import { execFile } from 'node:child_process';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join, relative, resolve } from 'node:path';
import { promisify } from 'node:util';
import { FILE_BYTES, NotReady, contactSheet, fileName, mergeRecords, recordEntry } from './checks.mjs';

export const ROOT = resolve(import.meta.dirname, '../../../..');
export const SCRATCH = join(ROOT, 'var/site-capture');
// Everything under ui/site/assets is published with the site, so the record is kept beside the pages' data instead.
const PICTURES = join(ROOT, 'ui/site/assets/screenshots');
const RECORD = join(ROOT, 'ui/site/features/captures.json');

export const run = promisify(execFile);

/** The directory and the record file a run writes to: the site's own, or both in the directory of a trial run. */
export function destination(out) {
  return out ? { out: resolve(out), record: join(resolve(out), 'captures.json') } : { out: PICTURES, record: RECORD };
}

/**
 * Stops the run unless ffmpeg is installed and has the libwebp encoder. The pictures are encoded
 * only after every scene has been taken, which is too late to learn that they cannot be.
 */
export async function requireEncoder() {
  const { stdout: encoders } = await run('ffmpeg', ['-hide_banner', '-encoders']).catch((error) => {
    throw new Error(`The pictures are encoded with ffmpeg, which could not be run: ${error.message}`);
  });
  // Each encoder is listed on a line of its own, as its capabilities, its name and a description.
  if (!/^\s*\S+\s+libwebp\s/m.test(encoders)) {
    throw new Error('The pictures are encoded as WebP, and this ffmpeg has no libwebp encoder.');
  }
}

/**
 * The newest commit that changed any of the paths, which is what the pictures show. The checkout
 * holds these paths as `revision` has them, or the run stops: no commit would describe the pictures.
 */
export async function newestCommit(paths, revision = 'HEAD') {
  await mkdir(join(SCRATCH, 'work'), { recursive: true });
  // An index of its own compares the checkout with the revision and leaves the user's index alone.
  const git = (...words) => run('git', words, { cwd: ROOT, env: { ...process.env, GIT_INDEX_FILE: join(SCRATCH, `work/index-${process.pid}`) } });
  await git('read-tree', revision);
  // It exits with 1 when a file differs, which the next command then names.
  await git('update-index', '-q', '--refresh').catch(() => {});
  const { stdout: changed } = await git('diff-files', '--name-only', '--', ...paths);
  const { stdout: added } = await git('ls-files', '--others', '--exclude-standard', '--', ...paths);
  if (changed + added !== '') {
    throw new Error(`The application differs from ${revision}, so no commit describes what the pictures would show:\n${(changed + added).trimEnd()}`);
  }
  const { stdout: commit } = await run('git', ['log', '-1', '--format=%H', revision, '--', ...paths], { cwd: ROOT });
  return commit.trim();
}

const pixels = async file => (await run('ffmpeg', ['-v', 'error', '-i', file, '-f', 'rawvideo', '-pix_fmt', 'rgba', 'pipe:1'], { encoding: 'buffer', maxBuffer: 2 ** 28 })).stdout;

/**
 * Writes one file of a picture and returns its bytes. The interface is lossless, because lossy
 * WebP blurs small text, and a file of the captured size must decode to the pixels the browser
 * drew. A frame of a film is lossy: it has no such edges, and is several times larger without loss.
 */
async function encode(source, target, { half, film }) {
  await run('ffmpeg', [
    '-v', 'error', '-y', '-i', source,
    ...(half ? ['-vf', 'scale=iw/2:ih/2:flags=area'] : []),
    '-c:v', 'libwebp', '-compression_level', '6',
    ...(film ? ['-quality', '90', '-pix_fmt', 'yuv420p'] : ['-lossless', '1', '-quality', '100', '-pix_fmt', 'bgra']),
    target,
  ]);
  if (!film && !half && !(await pixels(source)).equals(await pixels(target))) {
    throw new Error(`${target} does not hold the pixels that were captured.`);
  }
  return readFile(target);
}

/**
 * Writes every file of a picture into `out` and returns its record. `picture` has a `name`, the
 * `scene` it belongs to, the `views` it was captured in and the size of the smallest text in each,
 * `text`; a view holds a PNG for each appearance. `film` marks a frame of a film.
 */
async function writePicture(picture, out, stamp) {
  const wanted = Object.entries(picture.views).flatMap(([view, shots]) => Object.entries(shots).flatMap(([theme, png]) => (
    (view === 'full' ? [false, true] : [false]).map(half => ({ png, half, file: fileName(picture.name, view, theme, half) }))
  )));
  const written = await Promise.all(wanted.map(async ({ png, half, file }) => {
    const source = join(SCRATCH, 'work', file.replace(/webp$/, 'png'));
    await writeFile(source, png);
    return [file, await encode(source, join(out, file), { half, film: picture.film })];
  }));
  for (const [file, { length }] of written) {
    if (length > FILE_BYTES) throw new NotReady(`${file} would be ${length} bytes; a picture file has at most ${FILE_BYTES}`);
  }
  return recordEntry({ ...stamp, scene: picture.scene, text: picture.text, files: Object.fromEntries(written) });
}

/**
 * Writes the pictures of a run, their records and the contact sheet, and returns the reasons why a
 * picture was not written. The records of other pictures are kept.
 */
export async function writePictures(pictures, { out, record }, commit) {
  await mkdir(join(SCRATCH, 'work'), { recursive: true });
  await mkdir(out, { recursive: true });
  const stamp = { commit, date: new Date().toISOString().slice(0, 10) };
  const entries = {};
  const refused = [];
  for (const picture of pictures) {
    try {
      entries[picture.name] = await writePicture(picture, out, stamp);
    } catch (error) {
      if (!(error instanceof NotReady)) throw error;
      refused.push(`${picture.name}: ${error.message}`);
    }
  }
  const earlier = JSON.parse(await readFile(record, 'utf8').catch(() => '{}'));
  const records = mergeRecords(earlier, entries);
  await writeFile(record, `${JSON.stringify(records, null, 2)}\n`);

  const sheet = join(SCRATCH, 'contact-sheet.html');
  const written = pictures.filter(({ name }) => entries[name]);
  await writeFile(sheet, contactSheet(written, file => relative(dirname(sheet), join(out, file))));
  console.log(`Wrote ${written.length} picture(s) to ${out}, their records to ${record} and the contact sheet to ${sheet}.`);
  return refused;
}
