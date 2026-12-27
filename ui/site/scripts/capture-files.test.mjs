// What the capture scripts write to and generate: the destination of a run, the films and series of
// the sample library, and the directory a generator writes them into.
import assert from 'node:assert/strict';
import { mkdir, mkdtemp, readdir, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { BIG_BUCK_BUNNY, buildFilmManifest } from './capture/film-manifest.mjs';
import { ROOT, destination } from './capture/pictures.mjs';
import { announceFiles, clearEarlierRun, ownFiles } from './capture/sample-output.mjs';

const { films, series } = buildFilmManifest();
const unique = values => new Set(values).size === values.length;

test('a run writes to the site, and a trial run writes pictures and record to its own directory', () => {
  assert.deepEqual(destination(), { out: join(ROOT, 'ui/site/assets/screenshots'), record: join(ROOT, 'ui/site/features/captures.json') });
  assert.deepEqual(destination('/scratch/trial'), { out: '/scratch/trial', record: '/scratch/trial/captures.json' });
  assert.deepEqual(destination('trial'), { out: join(process.cwd(), 'trial'), record: join(process.cwd(), 'trial/captures.json') });
});

test('every film and series has a title and a plot of its own, a year and a length', () => {
  const entries = [...films, ...series];
  assert.ok(films.length > 0 && series.length > 0);
  assert.ok(unique([...entries, BIG_BUCK_BUNNY].map(({ title }) => title.toLowerCase())));
  assert.ok(unique([...entries, BIG_BUCK_BUNNY].map(({ plot }) => plot)));
  for (const { title, year, plot } of entries) {
    // A title names a folder and its files, and the scanner reads the year from the folder.
    assert.match(title, /^[A-Za-z0-9 ,'-]+$/);
    assert.ok(Number.isInteger(year) && year > 1950 && year <= new Date().getFullYear(), title);
    assert.ok(plot.trim().endsWith('.'), title);
  }
  for (const { title, minutes } of films) {
    assert.ok(Number.isInteger(minutes) && minutes > 0, title);
  }
});

test('every season has episodes, each with a length and a title that no other episode of the series has', () => {
  for (const { title, seasons } of series) {
    assert.ok(seasons.length > 0, title);
    assert.ok(seasons.every(episodes => episodes.length > 0), title);
    const episodes = seasons.flat();
    assert.ok(unique(episodes.map(episode => episode.title)), title);
    assert.ok(episodes.every(({ minutes }) => Number.isInteger(minutes) && minutes > 0), title);
  }
});

test('every poster is a drawing of its own with sound shapes', () => {
  const entries = [...films, ...series];
  assert.ok(unique(entries.map(({ art }) => art)));
  for (const { title, art, ink, place } of entries) {
    assert.match(art, /^<rect x="0" y="0" width="1000" height="1500" /, `${title} does not cover its poster`);
    // A shape computed from a missing number or list.
    assert.doesNotMatch(art, /NaN|undefined|null|Infinity|\[object|=""/, title);
    assert.equal(art.match(/<g /g)?.length, art.match(/<\/g>/g)?.length, title);
    assert.match(ink, /^#[0-9a-f]{6}$/, title);
    assert.ok(['top', 'bottom'].includes(place), title);
  }
});

test('building the films twice gives the same library', () => {
  assert.deepEqual(buildFilmManifest(), { films, series });
});

test('the one film that exists is credited to its studio under its license', () => {
  assert.equal(BIG_BUCK_BUNNY.title, 'Big Buck Bunny');
  assert.match(BIG_BUCK_BUNNY.tagline, /Blender Foundation.*CC BY 3\.0/);
  for (const seconds of [BIG_BUCK_BUNNY.posterFrame, BIG_BUCK_BUNNY.backdropFrame]) {
    assert.ok(seconds > 0 && seconds < BIG_BUCK_BUNNY.minutes * 60);
  }
});

async function inDirectory(run) {
  const directory = await mkdtemp(join(tmpdir(), 'sample-output-'));
  try {
    await run(directory);
  } finally {
    await rm(directory, { recursive: true, force: true });
  }
}

const present = async directory => (await readdir(directory, { recursive: true, withFileTypes: true }))
  .filter(entry => entry.isFile() && !entry.name.startsWith('.')).map(entry => entry.name).toSorted();

test('a generator replaces the files of its earlier run, also of one that was interrupted', () => inDirectory(async (directory) => {
  const output = join(directory, 'films');
  assert.deepEqual(await ownFiles(output), []);
  await clearEarlierRun(output);

  await announceFiles(output, ['Film/movie.nfo', 'Film/poster.jpg']);
  await mkdir(join(output, 'Film'));
  await writeFile(join(output, 'Film/movie.nfo'), 'plot');
  assert.deepEqual(await ownFiles(output), ['Film/movie.nfo', 'Film/poster.jpg']);

  await clearEarlierRun(output);
  assert.deepEqual(await present(output), []);
}));

test('a generator removes nothing from a directory that holds a file of another origin', () => inDirectory(async (output) => {
  await writeFile(join(output, 'holiday.mp4'), 'a film of the owner');
  await assert.rejects(ownFiles(output), { message: `Refusing to write into ${output}: it holds 1 file(s) this script did not create, such as holiday.mp4.` });

  await announceFiles(output, ['poster.jpg']);
  await writeFile(join(output, 'poster.jpg'), 'poster');
  await assert.rejects(clearEarlierRun(output), /holiday\.mp4/);
  assert.deepEqual(await present(output), ['holiday.mp4', 'poster.jpg']);
}));
