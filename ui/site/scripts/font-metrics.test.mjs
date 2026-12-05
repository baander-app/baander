import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { faceMetrics, siteMetrics } from './font-metrics.mjs';

const root = new URL('../../../', import.meta.url);
const metricsPath = fileURLToPath(new URL('./font-metrics.json', import.meta.url));
const faces = {
  ui: 'ui/site/node_modules/@fontsource-variable/geist/files/geist-latin-wght-normal.woff2',
  mono: 'ui/site/node_modules/@fontsource-variable/geist-mono/files/geist-mono-latin-wght-normal.woff2',
};

test('the committed metrics match the bundled faces they were extracted from', async () => {
  const committed = JSON.parse(await readFile(metricsPath, 'utf8'));
  assert.deepEqual(committed, siteMetrics(fileURLToPath(root)));
});

test('each face carries the weights the manual tables render and wider glyphs at heavier weights', () => {
  for (const [name, path] of Object.entries(faces)) {
    const face = faceMetrics(fileURLToPath(new URL(path, root)), { 400: { wght: 400 }, 700: { wght: 700 } });
    assert.equal(face.unitsPerEm, 1000);
    const narrow = face.weights[400][String('i'.charCodeAt(0))];
    const wide = face.weights[400][String('M'.charCodeAt(0))];
    if (name === 'mono') {
      assert.equal(wide, narrow, 'the mono face must keep every advance equal');
      assert.equal(face.weights[700][String('M'.charCodeAt(0))], wide, 'the mono face must keep its advance across weights');
    } else {
      assert.ok(wide > narrow, 'the interface face must advance M further than i');
      assert.ok(face.weights[700][String('M'.charCodeAt(0))] > wide, 'the interface face must widen M at weight 700');
    }
    assert.ok(face.weights[400].hasOwnProperty(String('—'.charCodeAt(0))), `${name}: the em dash must be covered`);
  }
});
