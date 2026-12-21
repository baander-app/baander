import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { auditDirectory, auditSource } from './check-layout-colors.mjs';

const scriptsDir = dirname(fileURLToPath(import.meta.url));
const qtRoot = resolve(scriptsDir, '..');

test('raw color literals are rejected', () => {
  const violations = auditSource('qml/desktop/screens/Example.qml', `
    Rectangle {
        color: "#66000000"
        border.color: Qt.rgba(0, 0, 0, 0.4)
        Rectangle { color: "white" }
        Rectangle { color: Qt.color("#ff0000") }
    }
  `);
  assert.ok(violations.some(v => v.includes('raw hex color literal')));
  assert.ok(violations.some(v => v.includes('raw color literal in Qt.rgba')));
  assert.ok(violations.some(v => v.includes('raw named color')));
  assert.ok(violations.some(v => v.includes('Qt.color')));
});

test('theme tokens, transparent and token-derived alpha are accepted', () => {
  assert.deepEqual(auditSource('qml/desktop/screens/Example.qml', `
    Rectangle {
        color: DesktopTheme.color.card
        border.color: DesktopTheme.color.border
        Rectangle {
            color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                            DesktopTheme.color.background.b, 0.5)
        }
        Rectangle { color: "transparent" }
    }
  `), []);
  assert.deepEqual(auditSource('qml/desktop/screens/equalizer/DesktopVisualizer.qml', `
    QtObject {
        function withAlpha(color, alpha) {
            return Qt.rgba(color.r, color.g, color.b, alpha);
        }
    }
  `), []);
});

test('comments are ignored', () => {
  assert.deepEqual(auditSource('qml/desktop/screens/Example.qml', `
    // color: "#ffffff"
    /* color: Qt.rgba(0, 0, 0, 0.5) */
    Rectangle { color: DesktopTheme.color.card }
  `), []);
});

test('wrapped text with an explicit height is rejected', () => {
  const violations = auditSource('qml/desktop/screens/Example.qml', `
    DesktopText {
        width: 120
        height: 32
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
        text: "A long caption"
    }
  `);
  assert.ok(violations.some(v => v.includes('wrapped text declares an explicit height')));
  assert.deepEqual(auditSource('qml/desktop/screens/Example.qml', `
    DesktopText {
        width: 120
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
        text: "A long caption"
    }
  `), []);
});

test('the current desktop QML tree passes the layout/color audit', () => {
  const result = auditDirectory();
  assert.ok(result.checked > 0);
  assert.deepEqual(result.violations, []);
  const run = spawnSync(process.execPath, [resolve(scriptsDir, 'check-layout-colors.mjs')], {
    cwd: qtRoot,
    encoding: 'utf8',
  });
  assert.equal(run.status, 0, run.stderr);
});
