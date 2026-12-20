#!/usr/bin/env node
/**
 * Fails when QML sets typography literals instead of theme roles.
 *
 * The design language keeps font family, size, weight, tracking, line height
 * and capitalization in the generated theme and the typography primitives.
 * Role weights must stay in 400..700; the dense 11px floor is a role size
 * override, not a literal pixelSize. Icon glyphs and the typography helper are
 * the only allowlisted files.
 *
 */

import { readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const scriptDir = dirname(fileURLToPath(import.meta.url));
const qtRoot = resolve(scriptDir, '..');

/** Files allowed to mention font properties because they define typography itself. */
export const ALLOWED_FILES = new Map([
  ['qml/components/TypeText.qml', 'TV typography primitive'],
  ['qml/desktop/components/DesktopText.qml', 'desktop typography primitive'],
  ['qml/typography/Typography.qml', 'shared script and input typography helper'],
  ['qml/desktop/components/DesktopIcon.qml', 'icon glyph text'],
  ['../design-tokens/build/qml/Theme.qml', 'generated TV theme'],
  ['../design-tokens/build/qml/DesktopTheme.qml', 'generated desktop theme'],
]);



const FONT_WEIGHT_NAMES = {
  Thin: 100,
  ExtraLight: 200,
  Light: 300,
  Normal: 400,
  Medium: 500,
  DemiBold: 600,
  SemiBold: 600,
  Bold: 700,
  ExtraBold: 800,
  Black: 900,
};

const FONT_PROPERTY = /\bfont\.(family|pixelSize|weight|letterSpacing|capitalization)\s*:\s*([^;\n{}]+)/g;
const STANDALONE_PROPERTY = /\b(lineHeight|letterSpacing|capitalization)\s*:\s*([^;\n{}]+)/g;
const WEIGHT_LITERAL = /\b(?:font\.)?weight\s*:\s*(?:(Font\.[A-Za-z]+)|\d+)/g;
const PIXEL_SIZE_LITERAL = /\bfont\.pixelSize\s*:\s*\d+(?:\.\d+)?/g;
const FONT_FAMILY_LITERAL = /\bfont\.family\s*:\s*["']/g;
const QT_FONT_CALL = /\bQt\.font\s*\(/g;
const WEIGHT_CONSTANT = /(?<![A-Za-z0-9_])(?:300|200|100|800|900)(?![0-9])/g;
const PROPORTIONAL_LINE_HEIGHT = /\blineHeightMode\s*:\s*Text\.ProportionalHeight\b/g;
const TEXT_PRIMITIVE_BLOCK = /\b(?:TypeText|DesktopText)\s*\{/g;
const FIXED_TEXT_HEIGHT = /^[ \t]*height\s*:\s*-?\d+(?:\.\d+)?[ \t]*$/gm;
const ELIDE_NONE = /\belide\s*:\s*Text\.ElideNone\b/;
const WRAP_MODE = /\bwrapMode\s*:/;

/** Removes QML line and block comments while preserving line numbers. */
export function stripComments(source) {
  let out = '';
  let i = 0;
  let state = 'code';
  while (i < source.length) {
    const ch = source[i];
    const next = source[i + 1];
    if (state === 'code') {
      if (ch === '/' && next === '/') {
        state = 'line-comment';
        out += '  ';
        i += 2;
        continue;
      }
      if (ch === '/' && next === '*') {
        state = 'block-comment';
        out += '  ';
        i += 2;
        continue;
      }
      if (ch === '"' || ch === "'") {
        state = ch === '"' ? 'double' : 'single';
      }
      out += ch;
      ++i;
    } else if (state === 'line-comment') {
      if (ch === '\n') {
        state = 'code';
        out += ch;
      } else {
        out += ' ';
      }
      ++i;
    } else if (state === 'block-comment') {
      if (ch === '*' && next === '/') {
        state = 'code';
        out += '  ';
        i += 2;
      } else {
        out += ch === '\n' ? '\n' : ' ';
        ++i;
      }
    } else {
      out += ch;
      if (ch === '\\' && i + 1 < source.length) {
        out += source[i + 1];
        i += 2;
        continue;
      }
      if ((state === 'double' && ch === '"') || (state === 'single' && ch === "'")) {
        state = 'code';
      }
      ++i;
    }
  }
  return out;
}

function lineOf(source, index) {
  let line = 1;
  for (let i = 0; i < index; ++i) {
    if (source[i] === '\n') ++line;
  }
  return line;
}

function normalizeFile(file) {
  return file.split(sep).join('/').replace(/^\.\//, '');
}

/**
 * Audits one QML source. `relativeFile` is relative to ui/qt for allowlist
 * lookup. Returns a list of violation messages.
 */
export function auditSource(relativeFile, source) {
  const file = normalizeFile(relativeFile);
  const allowed = ALLOWED_FILES.has(file);
  const stripped = stripComments(source);
  const violations = [];
  const add = (index, message) => {
    violations.push(`${file}:${lineOf(stripped, index)}: ${message}`);
  };

  for (const match of stripped.matchAll(PIXEL_SIZE_LITERAL)) {
    add(match.index, `literal pixel size "${match[0].trim()}"; use a TextRole`);
  }
  for (const match of stripped.matchAll(FONT_FAMILY_LITERAL)) {
    add(match.index, `literal font family "${match[0].trim()}"; use a TextRole`);
  }
  for (const match of stripped.matchAll(QT_FONT_CALL)) {
    if (file !== 'qml/typography/Typography.qml') {
      add(match.index, 'raw Qt.font() outside the shared typography helper; use a role or Typography.inputFont()');
    }
  }
  for (const match of stripped.matchAll(WEIGHT_LITERAL)) {
    const named = match[1]?.replace('Font.', '');
    const value = named ? FONT_WEIGHT_NAMES[named] : Number(/(\d+)/.exec(match[0])?.[1]);
    if (value !== undefined && (value < 400 || value > 700)) {
      add(match.index, `disallowed font weight ${named || value}; only 400..700 are permitted`);
    }
  }
  for (const match of stripped.matchAll(WEIGHT_CONSTANT)) {
    // Only inspect weight declarations/assignments, not unrelated numbers.
    const lineStart = stripped.lastIndexOf('\n', match.index) + 1;
    const lineEnd = stripped.indexOf('\n', match.index);
    const line = stripped.slice(lineStart, lineEnd === -1 ? undefined : lineEnd);
    if (/\b(?:font\.)?weight\s*:/.test(line)) {
      add(match.index, `disallowed font weight ${match[0]}; only 400..700 are permitted`);
    }
  }

  for (const match of stripped.matchAll(PROPORTIONAL_LINE_HEIGHT)) {
    add(match.index, 'Text.ProportionalHeight multiplies the natural font box; the typography engine resolves FixedHeight pixel lines');
  }
  for (const match of stripped.matchAll(TEXT_PRIMITIVE_BLOCK)) {
    let i = match.index + match[0].length;
    let depth = 1;
    while (i < stripped.length && depth > 0) {
      if (stripped[i] === '{') depth += 1;
      else if (stripped[i] === '}') depth -= 1;
      i += 1;
    }
    const block = stripped.slice(match.index, i);
    const fixedHeight = FIXED_TEXT_HEIGHT.exec(block);
    FIXED_TEXT_HEIGHT.lastIndex = 0;
    if (fixedHeight) {
      add(match.index + fixedHeight.index,
          'fixed height on a text primitive; size its container from implicitHeight and avoid clipping glyphs');
    }
    if (ELIDE_NONE.test(block) && !WRAP_MODE.test(block)) {
      add(match.index, 'single-line text must elide; pair Text.ElideNone with a wrapMode or leave the default ElideRight');
    }
  }
  if (!allowed) {
    for (const match of stripped.matchAll(FONT_PROPERTY)) {
      const property = match[1];
      const value = match[2].trim();
      // A complete font binding from the shared input helper is allowed.
      if (property === 'family' && /^Typography\./.test(value)) continue;
      add(match.index, `literal font.${property}; use a Typography role primitive instead`);
    }
    for (const match of stripped.matchAll(STANDALONE_PROPERTY)) {
      add(match.index, `literal ${match[1]}; use a Typography role primitive instead`);
    }
  } else if (file !== 'qml/desktop/components/DesktopIcon.qml') {
    // The primitives may bind properties to roles, but not to literal values.
    for (const match of stripped.matchAll(FONT_PROPERTY)) {
      const property = match[1];
      const value = match[2].trim();
      const literalString = /^["']/.test(value);
      const literalNumber = /^-?\d+(?:\.\d+)?$/.test(value);
      if (property === 'weight' && (literalNumber || /^Font\./.test(value))) {
        add(match.index, `literal font.weight in a typography primitive; bind it to a role`);
      } else if (literalString || (property !== 'family' && literalNumber)) {
        add(match.index, `literal font.${property} value in a typography primitive`);
      }
    }
  }
  return violations;
}

export function collectQmlFiles(directory) {
  const files = [];
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) {
      files.push(...collectQmlFiles(path));
    } else if (entry.isFile() && entry.name.endsWith('.qml')) {
      files.push(path);
    }
  }
  return files;
}

export function auditDirectory(directory = join(qtRoot, 'qml')) {
  const files = collectQmlFiles(directory);
  const violations = [];
  let checked = 0;
  for (const path of files) {
    const relativeFile = normalizeFile(relative(qtRoot, path));
    ++checked;
    const source = readFileSync(path, 'utf8');
    violations.push(...auditSource(relativeFile, source));
  }
  return { checked, violations };
}

function parseArgs(argv) {
  const options = { root: join(qtRoot, 'qml') };
  for (let i = 0; i < argv.length; ++i) {
    if (argv[i] === '--root' && argv[i + 1]) {
      options.root = resolve(argv[i + 1]);
      ++i;
    } else if (argv[i] === '--help' || argv[i] === '-h') {
      console.log('Usage: node ui/qt/scripts/check-typography.mjs [--root DIR]');
      process.exit(0);
    } else {
      console.error(`check-typography: unknown argument ${argv[i]}`);
      process.exit(2);
    }
  }
  return options;
}

function main() {
  const options = parseArgs(process.argv.slice(2));
  const result = auditDirectory(options.root, options);
  if (result.violations.length > 0) {
    console.error(`typography audit failed with ${result.violations.length} violation(s):`);
    for (const violation of result.violations) console.error(`  ${violation}`);
    process.exit(1);
  }
  console.log(`typography audit passed (${result.checked} QML files checked)`);
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  main();
}
