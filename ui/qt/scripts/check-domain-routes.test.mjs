import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { routesIn } from './check-domain-routes.mjs';

test('every route in a screen or a source is named with its line', () => {
  const root = mkdtempSync(join(tmpdir(), 'baander-domain-routes-'));
  try {
    mkdirSync(join(root, 'qml/music'), { recursive: true });
    mkdirSync(join(root, 'src'));
    writeFileSync(join(root, 'qml/music/Page.qml'), 'read("/api/albums/")\n\nread("/api/songs/" + id)\n');
    writeFileSync(join(root, 'qml/music/Card.qml'), 'Item {}\n');
    writeFileSync(join(root, 'src/api.cpp'), '#include "baander/client/api/failure.h"\nget(u"/api/devices"_s);\n');
    writeFileSync(join(root, 'src/notes.md'), '/api/devices\n');
    assert.deepEqual(routesIn(root), ['qml/music/Page.qml:1', 'qml/music/Page.qml:3', 'src/api.cpp:2']);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});
