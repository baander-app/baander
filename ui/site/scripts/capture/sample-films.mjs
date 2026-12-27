// Writes the film libraries that the website pictures are captured from:
//
//   node ui/site/scripts/capture/sample-films.mjs <output-directory>
//   node ui/site/scripts/capture/sample-films.mjs <output-directory> --big-buck-bunny <file>
//
// The first call writes invented films to <output-directory>/films and invented series to
// <output-directory>/series, each title in a folder of its own with the NFO file, the poster and the
// backdrop that Bånder's local metadata provider reads. Chromium draws the artwork, and ffmpeg
// turns each backdrop into a still video of the title's length. An earlier run's files are replaced.
//
// The second call adds Big Buck Bunny to the films from a copy of it on this computer, with a frame
// of the film as its backdrop and another, over the title, as its poster. The Movies page features
// the film that came last, so scan the first call's output before the second call.
import { execFile } from 'node:child_process';
import { constants } from 'node:fs';
import { copyFile, mkdir, mkdtemp, readFile, rm, stat, writeFile } from 'node:fs/promises';
import { availableParallelism, tmpdir } from 'node:os';
import { extname, join, resolve } from 'node:path';
import { parseArgs, promisify } from 'node:util';
import { chromium } from '@playwright/test';
import { BIG_BUCK_BUNNY, POSTER, buildFilmManifest } from './film-manifest.mjs';
import { announceFiles, clearEarlierRun, ownFiles } from './sample-output.mjs';

const BACKDROP = { width: 1920, height: 1080 };
const FONT = resolve(import.meta.dirname, '../../node_modules/@fontsource-variable/geist/files/geist-latin-wght-normal.woff2');
const run = promisify(execFile);

const escapeXml = text => String(text).replace(/[&<>"]/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[character]);
const element = (name, value) => (value === undefined ? '' : `  <${name}>${escapeXml(value)}</${name}>\n`);
const actor = ({ name, role, id }) => `  <actor>\n  ${element('name', name)}  ${element('role', role)}  ${element('tmdbid', id)}  </actor>\n`;
const nfo = (root, values, cast = []) => `<?xml version="1.0" encoding="UTF-8"?>\n<${root}>\n${Object.entries(values).map(([name, value]) => element(name, value)).join('')}${cast.map(actor).join('')}</${root}>\n`;
const folder = ({ title, year }) => `${title} (${year})`;
const two = number => String(number).padStart(2, '0');

/** Draws pages of artwork as JPEG files with one browser. */
async function openStudio() {
  const font = `data:font/woff2;base64,${(await readFile(FONT)).toString('base64')}`;
  const browser = await chromium.launch();
  const page = await browser.newPage({ deviceScaleFactor: 1 });
  const styles = `<style>
    @font-face { font-family: Geist; src: url(${font}) format('woff2'); font-weight: 100 900; }
    html, body { margin: 0; overflow: hidden; }
    svg, img { display: block; position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    h1 { position: absolute; left: 80px; right: 80px; margin: 0; font: 800 128px/0.98 Geist; letter-spacing: -0.035em; text-wrap: balance; }
    .top { top: 84px; }
    .bottom { bottom: 90px; }
  </style>`;
  const draw = async (body, size, file) => {
    await page.setViewportSize(size);
    await page.setContent(styles + body);
    await page.evaluate(() => Promise.all([document.fonts.load('800 128px Geist'), ...[...document.images].map(image => image.decode())]));
    await page.screenshot({ path: file, type: 'jpeg', quality: 92 });
  };
  const svg = (art, viewBox, turn = 0) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${viewBox}" preserveAspectRatio="xMidYMid slice" style="filter: hue-rotate(${turn}deg)">${art}</svg>`;
  const heading = ({ title, ink, place }) => `<h1 class="${place}" style="color: ${ink}">${escapeXml(title)}</h1>`;

  return {
    poster: (entry, file) => draw(svg(entry.art, `0 0 ${POSTER.width} ${POSTER.height}`) + heading(entry), POSTER, file),
    backdrop: (entry, file) => draw(svg(entry.art, `0 420 ${POSTER.width} 562`), BACKDROP, file),
    // The stills of a series are its drawing in other colors and seen from closer.
    still: (entry, index, file) => draw(svg(entry.art, `${60 + (index * 137) % 240} ${430 + (index * 71) % 160} 700 394`, (index * 47) % 360), { width: 960, height: 540 }, file),
    framePoster: async (frame, title, file) => draw(
      `<img src="data:image/png;base64,${(await readFile(frame)).toString('base64')}" alt="" style="height: 1130px; object-position: 70% 0">`
      + `<div style="position: absolute; inset: 1130px 0 0; background: #173a2a"></div>`
      + `<h1 style="top: 1185px; color: #f6efe2; font-size: 136px">${escapeXml(title)}</h1>`, POSTER, file),
    close: () => browser.close(),
  };
}

/** A silent still of a title's length: one frame a second, so an hour and a half takes seconds to write and few bytes. */
async function writeVideo(still, minutes, file) {
  await run('ffmpeg', [
    '-v', 'error', '-y', '-loop', '1', '-framerate', '1', '-i', still, '-t', String(minutes * 60),
    '-vf', 'scale=640:360', '-c:v', 'libx264', '-preset', 'ultrafast', '-tune', 'stillimage', '-pix_fmt', 'yuv420p', '-g', '60',
    '-bitexact', '-movflags', '+faststart', file,
  ]);
}

async function inParallel(jobs) {
  const queue = [...jobs];
  await Promise.all(Array.from({ length: Math.max(1, availableParallelism() >> 1) }, async () => {
    for (let job = queue.shift(); job; job = queue.shift()) await job();
  }));
}

async function writeInvented(films, series, output) {
  const filmRoot = join(output, 'films');
  const seriesRoot = join(output, 'series');
  const filmFiles = films.flatMap(film => ['movie.nfo', 'poster.jpg', 'backdrop.jpg', `${folder(film)}.mp4`].map(file => join(folder(film), file)));
  const episodes = series.flatMap(show => show.seasons.flatMap((season, seasonIndex) => season.map((episode, index) => ({
    show, season: seasonIndex + 1, number: index + 1, ...episode,
    base: join(folder(show), `Season ${two(seasonIndex + 1)}`, `${show.title} - S${two(seasonIndex + 1)}E${two(index + 1)}`),
  }))));
  await clearEarlierRun(filmRoot);
  await clearEarlierRun(seriesRoot);
  await announceFiles(filmRoot, filmFiles);
  await announceFiles(seriesRoot, [
    ...series.flatMap(show => ['tvshow.nfo', 'poster.jpg', 'backdrop.jpg'].map(file => join(folder(show), file))),
    ...episodes.flatMap(({ base }) => [`${base}.nfo`, `${base}-thumb.jpg`, `${base}.mp4`]),
  ]);

  const studio = await openStudio();
  try {
    for (const [root, entries] of [[filmRoot, films], [seriesRoot, series]]) {
      for (const entry of entries) {
        const directory = join(root, folder(entry));
        await mkdir(directory, { recursive: true });
        await studio.poster(entry, join(directory, 'poster.jpg'));
        await studio.backdrop(entry, join(directory, 'backdrop.jpg'));
        const { title, year, plot, cast } = entry;
        await writeFile(join(directory, root === filmRoot ? 'movie.nfo' : 'tvshow.nfo'), nfo(root === filmRoot ? 'movie' : 'tvshow', { title, year, plot }, cast));
      }
    }
    for (const [index, { show, season, number, title, base }] of episodes.entries()) {
      await mkdir(join(seriesRoot, folder(show), `Season ${two(season)}`), { recursive: true });
      await studio.still(show, index, join(seriesRoot, `${base}-thumb.jpg`));
      await writeFile(join(seriesRoot, `${base}.nfo`), nfo('episodedetails', { title, season, episode: number, aired: `${show.year + season - 1}-09-${two(number * 4)}` }));
    }
  } finally {
    await studio.close();
  }
  await inParallel([
    ...films.map(film => () => writeVideo(join(filmRoot, folder(film), 'backdrop.jpg'), film.minutes, join(filmRoot, folder(film), `${folder(film)}.mp4`))),
    ...episodes.map(({ base, minutes }) => () => writeVideo(join(seriesRoot, `${base}-thumb.jpg`), minutes, join(seriesRoot, `${base}.mp4`))),
  ]);
  console.log(`Wrote ${films.length} films to ${filmRoot} and ${series.length} series with ${episodes.length} episodes to ${seriesRoot}.`);
}

async function addBigBuckBunny(source, output) {
  const root = join(output, 'films');
  const name = folder(BIG_BUCK_BUNNY);
  const files = ['movie.nfo', 'poster.jpg', 'backdrop.jpg', `${name}${extname(source)}`].map(file => join(name, file));
  await stat(source);
  await announceFiles(root, [...new Set([...await ownFiles(root), ...files])]);
  await mkdir(join(root, name), { recursive: true });
  const scratch = await mkdtemp(join(tmpdir(), 'sample-films-'));
  const studio = await openStudio();
  try {
    const frameAt = async (seconds, file) => run('ffmpeg', ['-v', 'error', '-y', '-ss', String(seconds), '-i', source, '-frames:v', '1', '-q:v', '2', file]);
    await frameAt(BIG_BUCK_BUNNY.posterFrame, join(scratch, 'poster.png'));
    await studio.framePoster(join(scratch, 'poster.png'), BIG_BUCK_BUNNY.title, join(root, name, 'poster.jpg'));
    await frameAt(BIG_BUCK_BUNNY.backdropFrame, join(root, name, 'backdrop.jpg'));
  } finally {
    await studio.close();
    await rm(scratch, { recursive: true, force: true });
  }
  const { title, year, plot, tagline } = BIG_BUCK_BUNNY;
  await writeFile(join(root, name, 'movie.nfo'), nfo('movie', { title, year, plot, tagline }));
  await copyFile(source, join(root, name, `${name}${extname(source)}`), constants.COPYFILE_FICLONE);
  console.log(`Added ${title} to ${root}.`);
}

async function main() {
  const { values, positionals } = parseArgs({ options: { 'big-buck-bunny': { type: 'string' } }, allowPositionals: true });
  if (positionals.length !== 1) {
    throw new Error('Usage: node ui/site/scripts/capture/sample-films.mjs <output-directory> [--big-buck-bunny <file>]');
  }
  const output = resolve(positionals[0]);
  if (values['big-buck-bunny']) {
    await addBigBuckBunny(resolve(values['big-buck-bunny']), output);
    return;
  }
  const { films, series } = buildFilmManifest();
  await writeInvented(films, series, output);
}

try {
  await main();
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
