import { readFileSync, mkdirSync, writeFileSync, existsSync, rmSync } from 'node:fs';
import { generateWeb } from './web.mjs';
import { generateQml, generateDesktopQml } from './qml.mjs';
import { generateKotlin } from './kotlin.mjs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const MOODS = ['dark', 'warm', 'cool', 'balanced'];
const check = process.argv.includes('--check');
let stale = false;

// ── Helpers ──────────────────────────────────────────────────────────

function readJson(relPath) {
  return JSON.parse(readFileSync(join(__dirname, relPath), 'utf8'));
}

function writeOut(relPath, content) {
  const abs = join(__dirname, 'build', relPath);
  if (check) {
    if (!existsSync(abs) || readFileSync(abs, 'utf8') !== content) {
      console.error(`Stale generated output: ${relPath}`);
      stale = true;
    }
    return;
  }
  mkdirSync(dirname(abs), { recursive: true });
  writeFileSync(abs, content, 'utf8');
  console.log(`  ${relPath}`);
}

/** Deep-merge source onto target (source wins). */
function merge(target, source) {
  const result = { ...target };
  for (const [key, val] of Object.entries(source)) {
    if (val && typeof val === 'object' && !Array.isArray(val) && 'value' in val) {
      // Leaf token — override
      result[key] = val;
    } else if (val && typeof val === 'object' && !Array.isArray(val)) {
      result[key] = merge(result[key] || {}, val);
    } else {
      result[key] = val;
    }
  }
  return result;
}

/** Flatten { color: { background: { value, type } } } → [{ path: ['color','background'], ... }] */
function flatten(tree, prefix = []) {
  const out = [];
  for (const [key, val] of Object.entries(tree)) {
    if (val && typeof val === 'object' && 'value' in val) {
      out.push({ path: [...prefix, key], ...val });
    } else if (val && typeof val === 'object') {
      out.push(...flatten(val, [...prefix, key]));
    }
  }
  return out;
}

// ── Load base tokens ─────────────────────────────────────────────────

const baseFiles = ['colors', 'radii', 'spacing', 'typography', 'type', 'durations'];
let base = {};
for (const name of baseFiles) {
  base = merge(base, readJson(`tokens/base/${name}.json`));
}

// ── Resolve reference tokens (e.g. {font.ui} → value) ────────────────

function resolveRefs(tokens) {
  const flat = flatten(tokens);
  const lookup = {};
  for (const t of flat) {
    lookup[t.path.join('.')] = t.value;
  }

  function resolveObj(obj) {
    const result = {};
    for (const [key, val] of Object.entries(obj)) {
      if (val && typeof val === 'object' && 'value' in val) {
        let v = val.value;
        if (typeof v === 'string' && v.startsWith('{') && v.endsWith('}')) {
          const ref = v.slice(1, -1);
          v = lookup[ref] ?? v;
        }
        result[key] = { ...val, value: v };
      } else if (val && typeof val === 'object') {
        result[key] = resolveObj(val);
      } else {
        result[key] = val;
      }
    }
    return result;
  }
  return resolveObj(tokens);
}

const resolvedBase = resolveRefs(base);

const allMoods = readJson('tokens/mood/moods.json');
const accentPalette = readJson('tokens/accent/palette.json');
const semantics = readJson('tokens/web/semantic-colors.json');
const { paper } = readJson('tokens/reader.json');
const web = generateWeb(resolvedBase, allMoods, accentPalette, semantics, paper);
writeOut('web/theme.css', web.css);
writeOut('web/theme.ts', web.typescript);

for (const name of ['tokens.css', 'accent.css', ...MOODS.map(mood => `mood-${mood}.css`)]) {
  const path = join(__dirname, 'build/web', name);
  if (!existsSync(path)) continue;
  if (check) {
    console.error(`Obsolete generated output: web/${name}`);
    stale = true;
  } else {
    rmSync(path);
  }
}

// ── QML: the Qt client's theme singleton ─────────────────────────────

console.log('\n QML:');

const tvScale = readJson('tokens/tv/scale.json');
writeOut('qml/Theme.qml', generateQml(resolvedBase, web.themes.dark.violet.colors, tvScale));
writeOut('qml/DesktopTheme.qml', generateDesktopQml(resolvedBase, web.themes, accentPalette.accent, paper));

// ── Kotlin: the Android client's theme ───────────────────────────────

console.log('\n Kotlin:');

writeOut('android/Theme.kt', generateKotlin(resolvedBase, web.themes, accentPalette.accent, tvScale, readJson('tokens/well.json'), paper));

if (stale) process.exitCode = 1;
else console.log(check ? 'Design tokens are current.' : '\n Design tokens built successfully\n');
