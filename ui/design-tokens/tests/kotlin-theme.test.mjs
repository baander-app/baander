import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync, mkdtempSync, cpSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { THEMES, VALID_ACCENTS, VALID_MOODS, ACCENT_PALETTE } from '../build/web/theme.ts';
import { contrast } from '../web.mjs';

const root = fileURLToPath(new URL('..', import.meta.url));
const kotlin = readFileSync(join(root, 'build/android/Theme.kt'), 'utf8');
const pascal = name => name[0].toUpperCase() + name.slice(1);
const css = color => color === 'Color.Transparent' ? 'transparent' : `#${color.match(/^Color\(0xFF(\w{6})\)$/)[1].toLowerCase()}`;

/** The colors of one mood with one accent, read from its branch of `palette`. */
function palette(mood, accent) {
  const moodBranch = kotlin.split(`\n    Mood.${pascal(mood)} -> when (accent) {\n`)[1].split('\n    }\n')[0];
  const body = moodBranch.split(`        Accent.${pascal(accent)} -> Palette(\n`)[1].split('\n        )')[0];
  return Object.fromEntries([...body.matchAll(/(\w+) = (Color.+),$/gm)].map(([, key, value]) => [key, css(value)]));
}

/** The constants of one object, as numbers of their unit. */
function constants(name) {
  const body = kotlin.split(`\nobject ${name} {\n`)[1].split('\n}\n')[0];
  return Object.fromEntries([...body.matchAll(/val (\w+) = (-?[\d.]+)/g)].map(([, key, value]) => [key, Number(value)]));
}

function roles() {
  const body = kotlin.split('\nenum class TextRole(')[1].split(') {\n')[1].split('\n}\n')[0];
  return Object.fromEntries([...body.matchAll(/^    (\w+)\((.*)\),$/gm)].map(([, role, values]) => [
    role[0].toLowerCase() + role.slice(1),
    Object.fromEntries([...values.matchAll(/(\w+) = (-?[\w.]+?)(?:\.[se][pm])?(?=,|$)/g)]
      .map(([, key, value]) => [key, ['true', 'false'].includes(value) ? value === 'true' : Number(value)])),
  ]));
}

test('every mood and accent has the colors of the web app', () => {
  for (const mood of VALID_MOODS) {
    for (const accent of VALID_ACCENTS) {
      const { wellSecondaryText, ...colors } = palette(mood, accent);
      assert.deepEqual(colors, THEMES[mood][accent].colors, `${mood}/${accent}`);
      assert.ok(contrast(wellSecondaryText, colors.muted) >= 4.5, `${mood}/${accent}: ${wellSecondaryText}`);
    }
  }
  const accents = kotlin.match(/enum class Accent\(val color: Color\) \{\n([\s\S]*?)\n\}/)[1];
  assert.deepEqual(
    Object.fromEntries([...accents.matchAll(/(\w+)\((Color.+)\),$/gm)].map(([, key, value]) => [key, css(value)])),
    Object.fromEntries(Object.entries(ACCENT_PALETTE).map(([key, value]) => [pascal(key), value])),
  );
});

test('type roles carry the desktop and the phone size with their line heights', () => {
  const text = roles();
  const desktop = THEMES.dark.violet.text;
  const tokens = JSON.parse(readFileSync(join(root, 'tokens/base/type.json'), 'utf8')).text;
  assert.deepEqual(Object.keys(text).sort(), ['body', 'bodySm', 'caption', 'hero', 'label', 'monoSm', 'subtitle', 'timecode', 'title', 'titleLg']);
  assert.equal(text.hero.size, 40);
  assert.equal(text.hero.phoneSize, 34);
  assert.equal(text.body.phoneSize, 16);
  for (const [role, values] of Object.entries(text)) {
    const ratio = Number(desktop[`${role}LineHeight`]);
    assert.equal(values.size, parseFloat(desktop[`${role}Size`]), role);
    assert.equal(values.phoneSize, parseFloat(tokens[`${role}Size`].mobile ?? desktop[`${role}Size`]), role);
    assert.ok(Math.abs(values.lineHeight - values.size * ratio) < 0.01, role);
    assert.ok(Math.abs(values.phoneLineHeight - values.phoneSize * ratio) < 0.01, role);
    assert.equal(values.weight, Number(desktop[`${role}Weight`]), role);
    assert.equal(values.tracking, parseFloat(desktop[`${role}Tracking`]), role);
    assert.equal(values.mono, role === 'timecode' || role === 'monoSm', role);
    assert.equal(values.uppercase, role === 'label', role);
  }
});

test('the papers of the reader are the tokens, with a matrix that counts to 255', () => {
  const { paper } = JSON.parse(readFileSync(join(root, 'tokens/reader.json'), 'utf8'));
  const body = kotlin.split('\nobject ReaderPaper {\n')[1].split('\n}\n')[0];
  const [warm, dimmed] = body.match(/Color\(0xFF\w{6}\)/g).map(css);
  assert.deepEqual([warm, dimmed], [paper.warm.multiply, paper.dimmed.multiply]);
  const values = body.split('floatArrayOf(')[1].match(/-?[\d.]+(?=f)/g).map(Number);
  assert.deepEqual(values, [
    ...paper.inverted.matrix.flatMap(([red, green, blue, added]) => [red, green, blue, 0, added * 255]),
    0, 0, 0, 1, 0,
  ]);
});

test('the marks of the reader are the tokens for both kinds of paper', () => {
  const { marks } = JSON.parse(readFileSync(join(root, 'tokens/reader.json'), 'utf8'));
  const body = kotlin.split('\nenum class ReaderMarks(')[1].split('\n}\n')[0];
  for (const [paper, { find, edge, selection, cursor, ...highlights }] of Object.entries(marks)) {
    const entry = body.split(`\n    ${pascal(paper)}(\n`)[1].split('\n    ),')[0];
    const written = [...entry.matchAll(/Color\(0x(\w{2})(\w{6})\)/g)]
      .map(([, opacity, value]) => `#${value}${opacity === 'FF' ? '' : opacity}`.toLowerCase());
    const values = [...Object.values(highlights).flatMap(({ fill, line }) => [fill, line]), find, edge, selection, cursor];
    assert.deepEqual(written, values, paper);
  }
});

test('spacing, radii and durations are the web scale', () => {
  assert.deepEqual(constants('Space'), { Xs: 4, Sm: 8, Md: 16, Lg: 24, Xl: 32, Xl2: 48, Xl3: 64 });
  assert.deepEqual(constants('Radius'), { Sm: 6, Md: 8, Lg: 12, Xl: 16, Xl2: 18, Xl3: 22, Xl4: 26 });
  assert.deepEqual(constants('Durations'), { Hover: 60, Fast: 150, Normal: 200, Slow: 350 });
});

test('the TV canvas of 1920 by 1080 pixels lies on the 960 by 540 dp of an Android TV', () => {
  assert.deepEqual(constants('Tv'), {
    Width: 960, Height: 540, SafeAreaHorizontal: 48, SafeAreaVertical: 27, TileWidth: 120, FocusScale: 1.08,
  });
  assert.deepEqual(constants('Ring'), { Width: 2, Offset: 2 });
});

test('the well has the measures of the web app', () => {
  const source = readFileSync(join(root, '../web/src/shared/theme/well.ts'), 'utf8');
  const percents = name => [...source.matchAll(new RegExp(`--well-${name}: (\\d+)%;`, 'g'))].map(([, value]) => Number(value) / 100);
  const [lightDepth, darkDepth] = percents('depth');
  const [lightEdge, darkEdge] = percents('edge-opacity');
  const [lightLip, darkLip] = percents('lip-opacity');
  assert.deepEqual(constants('WellMeasures'), {
    Fade: percents('fade')[0],
    Lift: Number(source.match(/100% - \$\{present\('(\d+)%'\)\}\), white/)[1]) / 100,
    EdgeOffset: Number(source.match(/inset 0 (\d+)px \d+px/)[1]),
    EdgeBlur: Number(source.match(/inset 0 \d+px (\d+)px/)[1]),
    Lip: Number(source.match(/\n    0 (\d+)px 0 rgb\(255 255 255/)[1]),
    Handoff: Number(source.match(/WELL_HANDOFF = '(\d+)ms ease-out'/)[1]),
  });
  assert.match(kotlin, new RegExp(`Dark\\(depth = ${darkDepth}f, edge = ${darkEdge}f, lip = ${darkLip}f\\)`));
  assert.match(kotlin, new RegExp(`Light\\(depth = ${lightDepth}f, edge = ${lightEdge}f, lip = ${lightLip}f\\)`));
  // color-mix(in srgb, #8b8d97 85%, #f0f0f2), which the browser resolves to this value.
  assert.match(source, /--well-secondary-text: color-mix\(in srgb, var\(--color-muted-foreground\) 85%, var\(--color-foreground\)\)/);
  assert.equal(palette('dark', 'violet').wellSecondaryText, '#9a9ca5');
});

test('the stale check finds a changed Kotlin theme and a theme that no longer follows its tokens', () => {
  const directory = mkdtempSync(join(tmpdir(), 'baander-tokens-'));
  const check = () => spawnSync(process.execPath, ['build.mjs', '--check'], { cwd: directory, encoding: 'utf8' });
  try {
    for (const entry of ['tokens', 'build', 'build.mjs', 'web.mjs', 'qml.mjs', 'kotlin.mjs']) cpSync(join(root, entry), join(directory, entry), { recursive: true });
    assert.equal(check().status, 0);
    const theme = join(directory, 'build/android/Theme.kt');
    writeFileSync(theme, kotlin.replace('0xFF000000', '0xFF000001'));
    const edited = check();
    assert.equal(edited.status, 1);
    assert.equal(edited.stderr, 'Stale generated output: android/Theme.kt\n');
    writeFileSync(theme, kotlin);
    const well = join(directory, 'tokens/well.json');
    writeFileSync(well, readFileSync(well, 'utf8').replace('0.85', '0.8'));
    assert.equal(check().stderr, 'Stale generated output: android/Theme.kt\n');
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});
