// The pictures of the application the site publishes: each file is one the capture scripts wrote and
// recorded, and each picture is shown by the homepage or a feature page. Which files a picture must
// have, and their sizes, the site build checks.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

const site = join(import.meta.dirname, '..');
const directory = join(site, 'assets/screenshots');
const files = readdirSync(directory);
const records = JSON.parse(readFileSync(join(site, 'features/captures.json'), 'utf8'));
const recorded = Object.values(records).flatMap(record => Object.entries(record.files));
const sources = ['features', 'templates'].flatMap(folder => readdirSync(join(site, folder))
  .filter(file => file.endsWith('.php'))
  .map(file => readFileSync(join(site, folder, file), 'utf8'))).join('\n');

test('the directory holds the recorded files and nothing else', () => {
  assert.ok(recorded.length > 0);
  assert.deepEqual(files.toSorted(), recorded.map(([file]) => file).toSorted());
});

test('every file is the recorded one', () => {
  const sha256 = file => createHash('sha256').update(readFileSync(join(directory, file))).digest('hex');
  assert.deepEqual(recorded.filter(([file, hash]) => sha256(file) !== hash).map(([file]) => file), []);
});

test('the homepage or a feature page shows every picture', () => {
  const shown = name => new RegExp(`'(?:picture|name)' => '${name}'`).test(sources);
  assert.deepEqual(Object.keys(records).filter(name => !shown(name)), []);
});
