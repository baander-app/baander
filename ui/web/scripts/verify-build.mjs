import assert from 'node:assert/strict';
import { readFile, stat } from 'node:fs/promises';
import { brotliDecompressSync, gunzipSync } from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { resolve, relative, isAbsolute } from 'node:path';

const output = fileURLToPath(new URL('../../../public/', import.meta.url));
const manifest = JSON.parse(await readFile(resolve(output, '.vite/manifest.json'), 'utf8'));
const entrypoints = JSON.parse(await readFile(resolve(output, '.vite/entrypoints.json'), 'utf8'));
assert.equal(entrypoints.viteServer, null, 'Expected production Symfony entrypoints');
assert.ok(manifest['src/main.tsx']?.isEntry, 'Missing application entry');
assert.ok(entrypoints.entryPoints?.app, 'Missing Symfony app entrypoint');

for (const entry of Object.values(manifest)) {
  for (const asset of [entry.file, ...(entry.css ?? []), ...(entry.assets ?? [])]) {
    assert.equal(typeof asset, 'string', 'Invalid manifest asset');
    const path = resolve(output, asset);
    const within = relative(output, path);
    assert.ok(!within.startsWith('..') && !isAbsolute(within), 'Asset outside build output');
    assert.ok((await stat(path)).size > 0, `Missing or empty asset: ${asset}`);
  }
}
const worker = await readFile(resolve(output, 'auth-stream-worker.js'), 'utf8');
for (const event of ['fetch', 'push', 'notificationclick']) {
  assert.ok(worker.includes(`self.addEventListener("${event}"`), `The service worker does not handle ${event}`);
}

const PNG_SIGNATURE = '89504e470d0a1a0a';
/** The width and height from the header of a PNG file. */
async function pngSize(address) {
  const picture = await readFile(resolve(output, address.replace(/^\//, '')));
  assert.equal(picture.subarray(0, 8).toString('hex'), PNG_SIGNATURE, `Not a PNG file: ${address}`);
  return `${picture.readUInt32BE(16)}x${picture.readUInt32BE(20)}`;
}
// The build leaves these tracked files of public/ alone; an installed app and a push notification need them.
const { icons } = JSON.parse(await readFile(resolve(output, 'manifest.webmanifest'), 'utf8'));
assert.ok(icons.some(({ purpose }) => purpose === 'maskable'), 'Missing the maskable icon');
for (const { src, sizes } of icons) assert.equal(await pngSize(src), sizes, `Another size than the manifest says: ${src}`);
assert.equal(await pngSize('/icons/apple-touch-icon.png'), '180x180');
assert.equal(await pngSize('/icons/notification.png'), '192x192');

// The installation refuses an image that lacks a file its entry points name, scripts loaded on demand included.
const { js, css, preload, dynamic } = entrypoints.entryPoints.app;
for (const asset of [...preload, ...dynamic]) {
  assert.ok((await stat(resolve(output, asset.replace(/^\//, '')))).size > 0, `Missing or empty asset: ${asset}`);
}
assert.ok(manifest['src/shared/typography/east-asian-fonts.ts']?.css?.length > 0, 'Missing the Chinese, Japanese and Korean font rules');

// Every visitor waits for the start files; pages few people open belong in chunks of their own.
const START_BUDGET_KB = 560;
let startBytes = 0;
for (const asset of [...js, ...css, ...preload]) {
  const path = resolve(output, asset.replace(/^\//, ''));
  const plain = await readFile(path);
  const brotli = await readFile(`${path}.br`);
  assert.ok(brotliDecompressSync(brotli).equals(plain), `Brotli copy differs: ${asset}`);
  assert.ok(gunzipSync(await readFile(`${path}.gz`)).equals(plain), `Gzip copy differs: ${asset}`);
  startBytes += brotli.length;
}
const startKb = Math.round(startBytes / 1000);
assert.ok(startKb <= START_BUDGET_KB, `The start files take ${startKb} kB compressed, over the ${START_BUDGET_KB} kB budget`);
console.log(`Verified Symfony/Vite manifests, application assets, compressed start files (${startKb} kB), service worker and app icons`);
