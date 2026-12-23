#!/usr/bin/env node
/**
 * Fails when QML writes a member of a local object literal by a fixed name: `const q = {a: 1}; q.b = 2;`.
 *
 * Qt 6.12.1 compiles bindings and functions with typed signatures to C++, and the compiled code changes a
 * copy: `q` stays `{a: 1}`, without a warning, also when the member exists. Functions without types, tests
 * that load the QML from its source, and members written by a variable (`q[name] = 2`) are not affected.
 * Name the member in the literal, or build the object with `Object.assign({a: 1}, {b: 2})`.
 */

import { readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { collectQmlFiles, stripComments } from './check-typography.mjs';

const qtRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const LITERAL = /\b(?:const|let|var)\s+(\w+)\s*(?::\s*\w+\s*)?=\s*(?=\{)/g;

/** The index behind the brace that closes the block `source` is in at `start`, or that opens at `start`. */
function endOfBlock(source, start) {
  let depth = source[start] === '{' ? 0 : 1;
  for (let i = start; i < source.length; ++i) {
    if (source[i] === '{') depth += 1;
    else if (source[i] === '}' && --depth === 0) return i + 1;
  }
  return source.length;
}

/** @returns {string[]} one line per write that compiled QML loses */
export function auditSource(file, source) {
  const code = stripComments(source);
  const violations = [];
  for (const literal of code.matchAll(LITERAL)) {
    const start = endOfBlock(code, literal.index + literal[0].length);
    const scope = code.slice(start, endOfBlock(code, start));
    const write = new RegExp(
      `(?<![\\w.$])${literal[1]}(?:\\.\\w+|\\[\\s*(["'])[^"']*\\1\\s*\\])\\s*(?:=(?![=>])|(?:[-+*/%&|^]|\\?\\?|\\|\\||&&)=|\\+\\+|--)`, 'g');
    for (const found of scope.matchAll(write)) {
      const line = code.slice(0, start + found.index).split('\n').length;
      violations.push(`${file}:${line}: compiled QML loses "${found[0].trim()}". Name the member in the literal of "${literal[1]}".`);
    }
  }
  return violations;
}

function main() {
  const files = ['qml', 'src'].flatMap(directory => collectQmlFiles(join(qtRoot, directory)));
  const violations = files.flatMap(path => auditSource(relative(qtRoot, path).replaceAll('\\', '/'), readFileSync(path, 'utf8')));
  for (const violation of violations) console.error(violation);
  if (violations.length > 0) process.exitCode = 1;
  else console.log(`object literal audit passed (${files.length} QML files checked)`);
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) main();
