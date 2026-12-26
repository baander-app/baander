#!/usr/bin/env node
/**
 * Fails when a desktop control gives a screen reader no name, or shows a state that the reader does not get.
 *
 * It reads the properties that each QML object sets on itself. Text on screen is not enough: a label beside a
 * slider or a combo box belongs to no control.
 */

import { readFileSync } from 'node:fs';
import { basename, dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { collectQmlFiles, stripComments } from './check-typography.mjs';

const qtRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');

/** The properties of which one must name a control of the type. */
const NAMING = {
  DesktopSlider: ['accessibleName'],
  DesktopComboBox: ['accessibleName', 'label'],
  DesktopSwitch: ['accessibleName', 'text'],
  DesktopCheckBox: ['accessibleName', 'text'],
  DesktopTextField: ['accessibleName', 'label', 'placeholderText'],
  DesktopTextArea: ['accessibleName', 'label', 'placeholderText'],
  DesktopIconButton: ['accessibleName', 'tooltip', 'text'],
  DesktopButton: ['text'],
  AuthTextField: ['label', 'placeholder'],
  DesktopPopup: ['accessibleName'],
};
/** Only this file may hold a raw `Popup`, which has no property that names it. */
const POPUP_OWNER = 'DesktopPopup.qml';
/** Tab goes on to the named input inside these. */
const HANDS_FOCUS_ON = new Set(['DesktopTextField.qml', 'DesktopTextArea.qml']);
const BUTTONS = new Set(['DesktopButton', 'DesktopIconButton']);
/** These speak their error themselves, or are what speaks it. */
const SPEAKS_ERROR = new Set(['DesktopErrorText.qml', 'DesktopTextField.qml', 'DesktopTextArea.qml']);
const OBJECT = /(?:^|[\s{;:])([A-Z]\w*)\s*\{/g;
const INLINE_COMPONENT = /\bcomponent\s+(\w+)\s*:\s*$/;
const PROPERTY = /(?:^|[\n;{])\s*(?:(?:readonly\s+)?(?:default\s+)?property\s+[\w<>.]+\s+)?([A-Za-z_][\w.]*)\s*:/g;

/** The text of the object that opens at `open`, with nested blocks blanked out. */
function ownText(source, open) {
  let depth = 0;
  let own = '';
  for (let i = open; i < source.length; ++i) {
    if (source[i] === '{') ++depth;
    if (depth === 1 || source[i] === '\n') own += source[i];
    if (source[i] === '}' && --depth === 0) break;
  }
  return own;
}

function objectsOf(text) {
  return [...text.matchAll(OBJECT)].map(match => {
    const open = match.index + match[0].length - 1;
    const own = ownText(text, open);
    const before = text.slice(0, open).replace(/[A-Z]\w*\s*$/, '');
    return {
      type: match[1],
      line: text.slice(0, open).split('\n').length,
      own,
      set: new Set([...own.matchAll(PROPERTY)].map(found => found[1])),
      component: before.match(INLINE_COMPONENT)?.[1],
      root: before.split('\n').every(line => /^\s*(import|pragma)\b|^\s*$/.test(line)),
    };
  });
}

/** The object at the root of each file, by the type that the file declares. */
export function rootsOf(files) {
  return new Map(files.flatMap(({ file, source }) => objectsOf(stripComments(source)).filter(object => object.root)
    .map(object => [basename(file, '.qml'), object])));
}

/** The type that a rule knows below the types of the client's own, and what those set on the way. */
function resolved(object, declarations) {
  let { type, set } = object;
  for (let base = declarations.get(type); !NAMING[type] && base; base = declarations.get(type)) {
    set = set.union(base.set);
    if (base.type === type) break;
    type = base.type;
  }
  return { type, set };
}

/** `roots` holds the types that other files declare, from `rootsOf`. */
export function auditSource(file, source, roots = new Map()) {
  const objects = objectsOf(stripComments(source));
  const declarations = new Map([...roots, ...objects.filter(object => object.component).map(object => [object.component, object])]);
  const name = basename(file);
  const violations = [];
  for (const object of objects) {
    const { type, set } = resolved(object, declarations);
    const add = message => violations.push(`${file.split(sep).join('/')}:${object.line}: ${object.type} ${message}`);

    if (type === 'Popup' && name !== POPUP_OWNER) add('is a raw popup; use DesktopPopup, which has accessibleName');
    // The file of a component, or its declaration, leaves the name to whoever uses it.
    const naming = object.root || object.component ? undefined : NAMING[type];
    if (naming && !set.has('Accessible.name') && !naming.some(property => set.has(property))) {
      add(`has no name; set ${naming.join(', ')} or Accessible.name`);
    }
    if (set.has('iconOnly') && !set.has('Accessible.name') && /\btext\s*:[^\n;]*(""|'')/.test(object.own)) {
      add('empties `text`, its name; `iconOnly` alone hides the text');
    }
    if (BUTTONS.has(type) && set.has('checked') && !set.has('twoState') && !set.has('checkable') && !set.has('Accessible.role')) {
      add('binds `checked` without `twoState: true`, so a reader hears no state while it is off');
    }
    if (type === 'DesktopText' && /\n\s*color\s*:\s*DesktopTheme\.color\.destructive\s*(?:\n|$)/.test(object.own) && !SPEAKS_ERROR.has(name)) {
      add('shows an error that no reader hears; use DesktopErrorText, which speaks it');
    }
    if (/\bactiveFocusOnTab\s*:\s*true\b/.test(object.own) && !NAMING[type] && !NAMING[object.type] && !set.has('Accessible.role')
        && !(object.root && HANDS_FOCUS_ON.has(name))) {
      add('takes the focus from Tab without Accessible.role and Accessible.name');
    }
  }
  return violations;
}

export function auditDirectory(directory = join(qtRoot, 'qml', 'desktop')) {
  const files = collectQmlFiles(directory).map(path => ({ file: relative(qtRoot, path), source: readFileSync(path, 'utf8') }));
  const roots = rootsOf(files);
  return {
    checked: files.length,
    violations: files.flatMap(({ file, source }) => auditSource(file, source, roots)),
  };
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const { checked, violations } = auditDirectory(process.argv[2] ? resolve(process.argv[2]) : undefined);
  for (const violation of violations) console.error(violation);
  console.log(`check-accessible-names: ${checked} files, ${violations.length} violations`);
  process.exit(violations.length > 0 ? 1 : 0);
}
