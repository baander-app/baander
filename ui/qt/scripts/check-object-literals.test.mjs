import assert from 'node:assert/strict';
import { test } from 'node:test';
import { auditSource } from './check-object-literals.mjs';

const lines = source => auditSource('qml/Page.qml', source).map(violation => violation.split(': ')[0]);

test('a write by a fixed name to a local literal is named with its line', () => {
  assert.match(auditSource('qml/Page.qml', 'property var x: {\n  const q = {a: 1};\n  q.b = 2;\n  return q;\n}\n')[0],
    /^qml\/Page\.qml:3: compiled QML loses "q\.b =". Name the member in the literal of "q"\.$/);
  assert.deepEqual(lines('function f(): var { let q = {}; if (on) q.b = 2; return q; }'), ['qml/Page.qml:1']);
  assert.deepEqual(lines('function f(): var { const q = {a: {c: 1}}; q["a"] = 2; return q; }'), ['qml/Page.qml:1']);
  assert.deepEqual(lines('function f(): var { const q = {n: 1}; q.n += 2; q.n++; return q; }'), ['qml/Page.qml:1', 'qml/Page.qml:1']);
});

test('what compiled QML keeps is allowed', () => {
  assert.deepEqual(lines('function f(): var { const q = {}; q[key] = 2; return q; }'), []);
  assert.deepEqual(lines('function f(): bool { const q = {a: 1}; return q.a === 1 && q.a == 1 && q.a >= 1; }'), []);
  assert.deepEqual(lines('property var x: Object.assign({a: 1}, on ? {b: 2} : {})'), []);
  assert.deepEqual(lines('function f() { const q = {a: 1}; other.q.b = 2; }'), []);
  assert.deepEqual(lines('function f() { const q = {a: 1}; }\nfunction g(q) { q.b = 2; }'), []);
  assert.deepEqual(lines('function f() { const q = {a: 1}; // q.b = 2\n }'), []);
});
