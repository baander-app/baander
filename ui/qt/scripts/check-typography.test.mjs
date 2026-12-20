import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { auditDirectory, auditSource, stripComments } from './check-typography.mjs';

const scriptsDir = dirname(fileURLToPath(import.meta.url));
const qtRoot = resolve(scriptsDir, '..');

test('literal font properties are rejected outside the typography primitives', () => {
  const violations = auditSource('qml/screens/Example.qml', `
    Text {
        text: "Hello"
        font.family: "Geist"
        font.pixelSize: 15
        font.weight: 500
        font.letterSpacing: 1
        font.capitalization: Font.AllUppercase
        lineHeight: 1.5
    }
  `);
  assert.ok(violations.some(v => v.includes('font.family')));
  assert.ok(violations.some(v => v.includes('font.pixelSize')));
  assert.ok(violations.some(v => v.includes('font.weight')));
  assert.ok(violations.some(v => v.includes('font.letterSpacing')));
  assert.ok(violations.some(v => v.includes('font.capitalization')));
  assert.ok(violations.some(v => v.includes('lineHeight')));
});

test('role-bound primitives, weight overrides and input font bindings are accepted', () => {
  assert.deepEqual(auditSource('qml/desktop/components/DesktopText.qml', `
    Text {
        property int fontWeight: root.typeRole.weight
        font.family: root.family
        font.pixelSize: root.scriptRules.size
        font.weight: root.fontWeight
        font.letterSpacing: root.scriptRules.letterSpacing
        font.capitalization: root.typeRole.capitalization
        lineHeight: root.scriptRules.lineHeightPx
        lineHeightMode: root.scriptRules.lineHeightMode
        clip: true
    }
  `), []);
  assert.deepEqual(auditSource('qml/desktop/components/DesktopButton.qml', `
    DesktopText {
        fontWeight: DesktopTheme.font.weightSemiBold
    }
  `), []);
  assert.deepEqual(auditSource('qml/desktop/components/DesktopTextField.qml', `
    TextField {
        font: Typography.inputFont(DesktopTheme.text.body, DesktopTheme.font)
    }
  `), []);
});

test('disallowed weights and sizes are rejected everywhere', () => {
  const violations = auditSource('qml/components/TypeText.qml', `
    Text {
        font.pixelSize: 11
        font.weight: 300
        font.weight: Font.Light
        font.weight: 900
    }
  `);
  assert.ok(violations.some(v => v.includes('literal pixel size')));
  assert.ok(violations.some(v => v.includes('disallowed font weight 300')));
  assert.ok(violations.some(v => v.includes('disallowed font weight Light')));
  assert.ok(violations.some(v => v.includes('disallowed font weight 900')));
});

test('raw Qt.font calls are rejected outside the shared helper', () => {
  const violations = auditSource('qml/components/Example.qml', `
    Text { font: Qt.font({ family: "Geist", pixelSize: 15 }) }
  `);
  assert.ok(violations.some(v => v.includes('Qt.font()')));
  assert.deepEqual(auditSource('qml/typography/Typography.qml', `
    function inputFont(role, fonts) { return Qt.font({ family: fonts.ui, pixelSize: role.size }); }
  `), []);
});

test('icon glyphs may style glyph text, and comments are ignored', () => {
  assert.deepEqual(auditSource('qml/desktop/components/DesktopIcon.qml', `
    Text {
        font.family: DesktopTheme.font.ui
        font.pixelSize: root.size
    }
  `), []);
  assert.deepEqual(auditSource('qml/screens/Example.qml', `
    // font.pixelSize: 15
    /* font.weight: 300 */
    TypeText { typeRole: Theme.text.body }
  `), []);
  assert.equal(stripComments('Text { // font.pixelSize: 15\n}').includes('pixelSize'), false);
});

test('proportional line heights and unconstrained text primitives are rejected', () => {
  const proportional = auditSource('qml/screens/Example.qml', `
    Text {
        lineHeightMode: Text.ProportionalHeight
    }
  `);
  assert.ok(proportional.some(v => v.includes('ProportionalHeight')));

  const fixedHeight = auditSource('qml/screens/Example.qml', `
    DesktopText {
        height: 12
        text: "Clipped"
    }
  `);
  assert.ok(fixedHeight.some(v => v.includes('fixed height on a text primitive')));

  const noElide = auditSource('qml/screens/Example.qml', `
    DesktopText {
        width: 80
        text: "Long label"
        elide: Text.ElideNone
    }
  `);
  assert.ok(noElide.some(v => v.includes('single-line text must elide')));

  assert.deepEqual(auditSource('qml/screens/Example.qml', `
    DesktopText {
        width: 80
        text: "Long label"
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }
  `), []);
});

test('the current QML tree passes the typography audit', () => {
  const result = auditDirectory();
  assert.ok(result.checked > 0);
  assert.deepEqual(result.violations, []);
  const run = spawnSync(process.execPath, [resolve(scriptsDir, 'check-typography.mjs')], {
    cwd: qtRoot,
    encoding: 'utf8',
  });
  assert.equal(run.status, 0, run.stderr);
});
