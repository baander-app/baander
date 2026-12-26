import assert from 'node:assert/strict';
import { test } from 'node:test';
import { auditSource, rootsOf } from './check-accessible-names.mjs';

const found = (body, file = 'qml/desktop/screens/Page.qml') =>
  auditSource(file, `import QtQuick\n\nItem {\n${body}\n}\n`).map(line => line.replace(/^\S+ /, ''));

test('a control needs a name of its own, not a label beside it', () => {
  assert.deepEqual(found('DesktopText { text: "Volume" }\nDesktopSlider { value: 1 }'), [
    'DesktopSlider has no name; set accessibleName or Accessible.name',
  ]);
  assert.deepEqual(found('DesktopSlider { accessibleName: "Volume" }\nDesktopComboBox { label: "Order" }'), []);
  assert.deepEqual(found('DesktopSwitch { Rectangle { property string text: "" } }').length, 1);
});

test('a button that hides its text keeps it as its name', () => {
  assert.equal(found('DesktopButton { iconOnly: narrow; text: narrow ? "" : label }').length, 1);
  assert.deepEqual(found('DesktopButton { iconOnly: narrow; text: label }'), []);
  assert.deepEqual(found('DesktopButton { text: label + (extra ? " · " + extra : "") }'), []);
});

test('the line of the control is named', () => {
  assert.match(auditSource('qml/desktop/screens/Page.qml', 'Item {\n    DesktopSwitch {\n    }\n}\n')[0], /Page\.qml:2: /);
});

test('a button that binds its state says so while the state is off', () => {
  assert.equal(found('DesktopButton { text: "Shuffle"; checked: on }').length, 1);
  assert.deepEqual(found('DesktopButton { text: "Shuffle"; twoState: true; checked: on }'), []);
  assert.deepEqual(found('DesktopButton { text: "Tab"; Accessible.role: Accessible.PageTab; checked: on }'), []);
});

test('a stop of Tab has a role', () => {
  assert.equal(found('FocusScope { activeFocusOnTab: true }').length, 1);
  assert.deepEqual(found('FocusScope { activeFocusOnTab: true; Accessible.role: Accessible.ListItem }'), []);
  assert.deepEqual(found('FocusScope { activeFocusOnTab: false }'), []);
});

test('only the shared popup is a raw one', () => {
  assert.equal(found('Popup { id: menu }').length, 1);
  assert.equal(found('DesktopPopup { id: menu }').length, 1);
  assert.deepEqual(found('DesktopPopup { accessibleName: "Columns" }'), []);
  assert.deepEqual(auditSource('qml/desktop/components/DesktopPopup.qml', 'Popup {\n}\n'), []);
});

test('the file and the declaration of a component leave the name to their users', () => {
  assert.deepEqual(auditSource('qml/desktop/screens/Zoom.qml', 'import QtQuick\n/** Zoom */\nDesktopSlider {\n}\n'), []);
  assert.deepEqual(found('component Choice: DesktopCheckBox { checked: true }\nChoice { text: "HDR" }'), []);
  assert.deepEqual(found('component Choice: DesktopCheckBox { checked: true }\nChoice { }'), [
    'Choice has no name; set accessibleName, text or Accessible.name',
  ]);
});

test('a control of another file needs what its own type needs', () => {
  const roots = rootsOf([
    { file: 'qml/desktop/Link.qml', source: 'import QtQuick\n\nDesktopButton {\n    variant: "link"\n}\n' },
    { file: 'qml/desktop/SiteLink.qml', source: 'Link {\n}\n' },
    { file: 'qml/desktop/Chip.qml', source: 'DesktopButton {\n    text: "Party"\n}\n' },
  ]);
  const inPage = body => auditSource('Page.qml', `Item {\n${body}\n}\n`, roots).length;
  assert.equal(inPage('SiteLink { }'), 1);
  assert.equal(inPage('SiteLink { text: "The Movie Database" }'), 0);
  assert.equal(inPage('Chip { }'), 0);
  assert.equal(inPage('Chip { checked: open }'), 1);
});

test('an error is spoken', () => {
  const error = '\n    text: root.error\n    color: DesktopTheme.color.destructive\n';
  assert.deepEqual(found(`DesktopText {${error}}`), ['DesktopText shows an error that no reader hears; use DesktopErrorText, which speaks it']);
  assert.equal(found(`component Notice: DesktopText {}\nNotice {${error}}`).length, 1);
  assert.deepEqual(found(`DesktopErrorText {${error}}`), []);
  assert.deepEqual(found('DesktopText {\n    color: failed ? DesktopTheme.color.destructive : DesktopTheme.color.foreground\n}'), []);
});

test('comments do not count', () => {
  assert.equal(found('DesktopSwitch { // text: "On"\n}').length, 1);
});
