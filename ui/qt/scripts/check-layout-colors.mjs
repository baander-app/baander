#!/usr/bin/env node
/**
 * Fails when desktop QML sets a raw color literal or gives wrapped text a fixed height.
 *
 * Colors come from the generated DesktopTheme palette; alpha compositing uses token
 * components (`Qt.rgba(DesktopTheme.color.x.r, ...)`) or local color components. The
 * allowlist below is for reviewed compositing helpers only.
 */

import { readFileSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { collectQmlFiles, stripComments } from './check-typography.mjs';

const scriptDir = dirname(fileURLToPath(import.meta.url));
const qtRoot = resolve(scriptDir, '..');

/** Files allowed to contain reviewed color literals or wrapped-text fixed heights. */
export const ALLOWED_FILES = new Set();

const NAMED_COLORS = 'white|black|red|green|blue|gray|grey|yellow|orange|purple|violet|cyan|magenta';
const HEX_STRING = /(["'])#[0-9a-fA-F]{3,8}\1/g;
const NAMED_COLOR = new RegExp(
  `\\bcolor\\s*:\\s*["'](?:${NAMED_COLORS})["']`, 'gi');
const QT_RGBA_CALL = /\bQt\.(?:rgba|hsla)\s*\(/g;
const QT_COLOR_CALL = /\bQt\.color\s*\(/g;
const DESKTOP_TEXT_BLOCK = /\bDesktopText\s*\{/g;
const HEIGHT_PROPERTY = /\bheight\s*:\s*([^;}\n]+)/;
const WRAP_MODE = /\bwrapMode\s*:/;

function lineOf(source, index) {
  let line = 1;
  for (let i = 0; i < index; ++i) {
    if (source[i] === '\n') ++line;
  }
  return line;
}

function matchingParen(source, open) {
  let depth = 0;
  for (let i = open; i < source.length; ++i) {
    if (source[i] === '(') depth += 1;
    else if (source[i] === ')') {
      depth -= 1;
      if (depth === 0) return i;
    }
  }
  return source.length - 1;
}

function normalizeFile(file) {
  return file.split(sep).join('/').replace(/^\.\//, '');
}

function isNumericArgument(text) {
  return /^\s*(?:[+-]?(?:\d|\.\d)|0x)/.test(text);
}

/**
 * Audits one desktop QML source. `relativeFile` is relative to ui/qt for allowlist
 * lookup. Returns a list of violation messages.
 */
export function auditSource(relativeFile, source) {
  const file = normalizeFile(relativeFile);
  if (ALLOWED_FILES.has(file)) return [];
  const stripped = stripComments(source);
  const violations = [];
  const add = (index, message) => {
    violations.push(`${file}:${lineOf(stripped, index)}: ${message}`);
  };

  for (const match of stripped.matchAll(HEX_STRING)) {
    add(match.index, `raw hex color literal ${match[0]}; use a DesktopTheme color token`);
  }
  for (const match of stripped.matchAll(NAMED_COLOR)) {
    add(match.index, `raw named color ${match[0]}; use a DesktopTheme color token or transparent`);
  }
  for (const match of stripped.matchAll(QT_RGBA_CALL)) {
    const open = match.index + match[0].length - 1;
    const close = matchingParen(stripped, open);
    const args = stripped.slice(open + 1, close);
    if (isNumericArgument(args)) {
      add(match.index, `raw color literal in ${match[0].trim()}; derive colors from DesktopTheme tokens`);
    }
  }
  for (const match of stripped.matchAll(QT_COLOR_CALL)) {
    add(match.index, 'raw Qt.color() call; use a DesktopTheme color token');
  }

  for (const match of stripped.matchAll(DESKTOP_TEXT_BLOCK)) {
    let i = match.index + match[0].length;
    let depth = 1;
    while (i < stripped.length && depth > 0) {
      if (stripped[i] === '{') depth += 1;
      else if (stripped[i] === '}') depth -= 1;
      i += 1;
    }
    const block = stripped.slice(match.index, i);
    if (!WRAP_MODE.test(block)) continue;
    const height = HEIGHT_PROPERTY.exec(block);
    if (height) {
      add(match.index + height.index,
          'wrapped text declares an explicit height; size its container from implicitHeight instead of clipping lines');
    }
  }

  return violations;
}

export function auditDirectory(directory = join(qtRoot, 'qml', 'desktop')) {
  const files = collectQmlFiles(directory);
  const violations = [];
  let checked = 0;
  for (const path of files) {
    const relativeFile = normalizeFile(relative(qtRoot, path));
    ++checked;
    violations.push(...auditSource(relativeFile, readFileSync(path, 'utf8')));
  }
  return { checked, violations };
}

function parseArgs(argv) {
  const options = { root: join(qtRoot, 'qml', 'desktop') };
  for (let i = 0; i < argv.length; ++i) {
    if (argv[i] === '--root' && argv[i + 1]) {
      options.root = resolve(argv[i + 1]);
      ++i;
    } else if (argv[i] === '--help' || argv[i] === '-h') {
      console.log('Usage: node ui/qt/scripts/check-layout-colors.mjs [--root DIR]');
      process.exit(0);
    } else {
      console.error(`check-layout-colors: unknown argument ${argv[i]}`);
      process.exit(2);
    }
  }
  return options;
}

function main() {
  const options = parseArgs(process.argv.slice(2));
  const result = auditDirectory(options.root);
  if (result.violations.length > 0) {
    console.error(`layout/color audit failed with ${result.violations.length} violation(s):`);
    for (const violation of result.violations) console.error(`  ${violation}`);
    process.exit(1);
  }
  console.log(`layout/color audit passed (${result.checked} QML files checked)`);
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  main();
}
