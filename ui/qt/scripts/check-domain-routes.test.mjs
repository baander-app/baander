import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { countRoutes, differences } from './check-domain-routes.mjs';

test('routes are counted per file of the screens and the sources', () => {
  const root = mkdtempSync(join(tmpdir(), 'baander-domain-routes-'));
  try {
    mkdirSync(join(root, 'qml/music'), { recursive: true });
    mkdirSync(join(root, 'src'));
    writeFileSync(join(root, 'qml/music/Page.qml'), 'read("/api/albums/")\nread("/api/songs/" + id)\n');
    writeFileSync(join(root, 'qml/music/Card.qml'), 'Item {}\n');
    writeFileSync(join(root, 'src/api.cpp'), '#include "baander/client/api/failure.h"\nget(u"/api/devices"_s);\n');
    writeFileSync(join(root, 'src/notes.md'), '/api/devices\n');
    assert.deepEqual(countRoutes(root), { 'qml/music/Page.qml': 2, 'src/api.cpp': 1 });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test('a new file, a raised count and a list that is too long are named', () => {
  assert.deepEqual(differences({ 'qml/A.qml': 2 }, { 'qml/A.qml': 2 }), []);
  assert.match(differences({ 'qml/New.qml': 1 }, {})[0], /^qml\/New\.qml: 1 routes, 0 allowed\./);
  assert.match(differences({ 'qml/A.qml': 3 }, { 'qml/A.qml': 2 })[0], /^qml\/A\.qml: 3 routes, 2 allowed\./);
  assert.match(differences({ 'qml/A.qml': 1 }, { 'qml/A.qml': 2 })[0], /--write/);
  assert.match(differences({}, { 'qml/A.qml': 2 })[0], /^qml\/A\.qml: 0 routes, 2 in the list\./);
});
