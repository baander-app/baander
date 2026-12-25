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
assert.ok((await stat(resolve(output, 'auth-stream-worker.js'))).size > 0, 'Missing auth worker');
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
console.log(`Verified Symfony/Vite manifests, application assets, compressed start files (${startKb} kB), and auth worker`);
