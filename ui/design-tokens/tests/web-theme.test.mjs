import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync, mkdtempSync, cpSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { THEMES, VALID_MOODS, VALID_ACCENTS } from '../build/web/theme.ts';

const root = fileURLToPath(new URL('..', import.meta.url));
const css = readFileSync(join(root, 'build/web/theme.css'), 'utf8');

// This deliberately measures the emitted values independently of the generator.
function contrast(first, second) {
  function luminance(hex) {
    const rgb = [1, 3, 5].map(index => parseInt(hex.slice(index, index + 2), 16) / 255);
    const linear = rgb.map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
    return linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722;
  }
  const a = luminance(first);
  const b = luminance(second);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

function assertContrast(colors, foreground, background, minimum) {
  const actual = contrast(colors[foreground], colors[background]);
  assert.ok(actual >= minimum, `${foreground} on ${background}: ${actual.toFixed(3)} < ${minimum}`);
}

for (const mood of VALID_MOODS) {
  for (const accent of VALID_ACCENTS) {
    const theme = THEMES[mood][accent];
    test(`${mood}/${accent} meets text, state and indicator contrast`, () => {
      const colors = theme.colors;
      for (const surface of ['background', 'card', 'popover', 'sidebar', 'secondary', 'muted', 'highlight']) {
        for (const text of ['foreground', 'mutedForeground', 'accentText', 'destructive', 'success', 'warning', 'info']) {
          assertContrast(colors, text, surface, 4.5);
        }
        for (const indicator of ['ring', 'inputBoundary', 'primary', 'primaryHover', 'primaryPressed']) {
          assertContrast(colors, indicator, surface, 3);
        }
        for (const [state, minimum] of [['hover', 1.12], ['pressed', 1.25], ['selected', 1.4]]) {
          assertContrast(colors, state, surface, minimum);
        }
      }
      for (const fill of ['primary', 'primaryHover', 'primaryPressed']) {
        assertContrast(colors, 'primaryForeground', fill, 4.5);
      }
      for (const fill of ['destructive', 'destructiveHover', 'destructivePressed']) {
        assertContrast(colors, 'destructiveForeground', fill, 4.5);
      }
      for (const state of ['hover', 'pressed', 'selected']) {
        for (const text of ['foreground', 'stateAccentText', 'stateMutedForeground', 'stateDestructive']) {
          assertContrast(colors, text, state, 4.5);
        }
      }
      assertContrast(colors, 'selected', 'hover', 1.2);
      assertContrast(colors, 'pressed', 'hover', 1.05);
      if (accent === 'white') assert.equal(colors.stateAccentText, colors.foreground);
      for (const status of ['success', 'warning', 'info']) {
        assertContrast(colors, `${status}Foreground`, status, 4.5);
      }
      for (const [foreground, surface] of [['cardForeground', 'card'], ['popoverForeground', 'popover'], ['sidebarForeground', 'sidebar'], ['secondaryForeground', 'secondary'], ['highlightForeground', 'highlight']]) {
        assertContrast(colors, foreground, surface, 4.5);
      }
    });
    test(`${mood}/${accent} CSS and runtime colors agree`, () => {
      const selector = `:root[data-theme="${mood}"][data-accent="${accent}"]`;
      const block = css.slice(css.indexOf(selector)).split('{')[1].split('}')[0];
      const declarations = Object.fromEntries([...block.matchAll(/--color-([\w-]+): ([^;]+);/g)].map(match => [match[1], match[2]]));
      assert.equal(Object.keys(declarations).length, Object.keys(theme.colors).length);
      for (const [key, value] of Object.entries(theme.colors)) {
        const name = key.replace(/([a-z])([A-Z])/g, '$1-$2').replace(/([a-z])(\d)/g, '$1-$2').toLowerCase();
        assert.equal(declarations[name], value, name);
      }
    });
  }
}

test('CSS defaults to dark/violet and supports either missing root attribute', () => {
  const defaults = css.split(':root {')[1].split('}')[0];
  assert.ok(defaults.includes(`--color-primary: ${THEMES.dark.violet.colors.primary};`));
  assert.ok(defaults.includes(`--radius-md: ${THEMES.dark.violet.radii.md};`));
  for (const mood of VALID_MOODS) assert.ok(css.includes(`:root[data-theme="${mood}"]:not([data-accent])`));
  for (const accent of VALID_ACCENTS) assert.ok(css.includes(`:root:not([data-theme])[data-accent="${accent}"]`));
  assert.ok(!css.includes('--color-accent:'));
});

test('the papers of the reader are colors that multiply a page, and a function that turns its lightness round', () => {
  assert.match(css, /--reader-paper-warm: #f6e6c8;/);
  assert.match(css, /--reader-paper-dimmed: #adadad;/);
  assert.match(css, /--reader-paper-inverted: invert\(1\) hue-rotate\(180deg\);/);
});

test('the matrix of the inverted paper is what the CSS functions do: it swaps black and white and keeps the hue', () => {
  const { paper: { inverted: { matrix } } } = JSON.parse(readFileSync(join(root, 'tokens/reader.json'), 'utf8'));
  // The rotation of the hue by half a turn, as the Filter Effects specification defines it.
  const luminance = [0.213, 0.715, 0.072];
  const rotated = [0, 1, 2].map(row => luminance.map((share, column) => 2 * share - (row === column ? 1 : 0)));
  matrix.forEach(([red, green, blue, added], row) => {
    [red, green, blue].forEach((value, column) => assert.ok(Math.abs(value + rotated[row][column]) < 1e-9, `${row}/${column}`));
    assert.equal(added, 1);
  });
});

test('the marks over a page keep the words readable, and their lines show on white and on black pages', () => {
  const { marks } = JSON.parse(readFileSync(join(root, 'tokens/reader.json'), 'utf8'));
  const channel = (hex, index) => parseInt(hex.slice(index, index + 2), 16);
  const over = (color, page) => {
    const opacity = channel(color, 7) / 255;
    const channels = [1, 3, 5].map(index => Math.round(channel(color, index) * opacity + channel(page, index) * (1 - opacity)));
    return `#${channels.map(value => value.toString(16).padStart(2, '0')).join('')}`;
  };
  for (const [paper, page, words] of [['light', '#ffffff', '#000000'], ['inverted', '#000000', '#ffffff']]) {
    const { find, edge, selection, cursor, ...highlights } = marks[paper];
    assert.deepEqual(Object.keys(highlights), ['yellow', 'green', 'blue', 'pink']);
    const fills = Object.values(highlights).map(({ fill }) => fill);
    for (const fill of [selection, ...fills]) {
      assert.ok(contrast(over(fill, words), over(fill, page)) >= 4.5, `${paper} ${fill}`);
    }
    for (const line of [find, ...Object.values(highlights).map(mark => mark.line)]) {
      for (const surface of [page, words]) assert.ok(contrast(line, surface) >= 2.95, `${paper} ${line} on ${surface}`);
    }
    // The cursor may lie on a picture of its own color, where the edge shows it.
    assert.ok(contrast(cursor, edge) >= 3, paper);
    assert.equal(new Set(fills.map(fill => fill.slice(7))).size, 1, 'one opacity for all fills');
  }
  assert.match(css, /--reader-marks-light-yellow-fill: #ffd000;/);
  assert.match(css, /--reader-marks-light-fill-opacity: 0\.4;/);
  assert.match(css, /--reader-marks-inverted-selection-opacity: 0\.45;/);
});

test('generation is reproducible and stale checking never writes output', () => {
  const directory = mkdtempSync(join(tmpdir(), 'baander-tokens-'));
  try {
    for (const entry of ['tokens', 'build', 'build.mjs', 'web.mjs', 'qml.mjs', 'kotlin.mjs']) cpSync(join(root, entry), join(directory, entry), { recursive: true });
    const current = spawnSync(process.execPath, ['build.mjs', '--check'], { cwd: directory, encoding: 'utf8' });
    assert.equal(current.status, 0, current.stderr);
    const path = join(directory, 'build/web/theme.css');
    writeFileSync(path, 'stale output');
    const stale = spawnSync(process.execPath, ['build.mjs', '--check'], { cwd: directory, encoding: 'utf8' });
    assert.equal(stale.status, 1);
    assert.match(stale.stderr, /Stale generated output: web\/theme.css/);
    assert.equal(readFileSync(path, 'utf8'), 'stale output');
    const rebuild = spawnSync(process.execPath, ['build.mjs'], { cwd: directory, encoding: 'utf8' });
    assert.equal(rebuild.status, 0, rebuild.stderr);
    assert.equal(readFileSync(path, 'utf8'), css);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});
