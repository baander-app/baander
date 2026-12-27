import assert from 'node:assert/strict';
import { test } from 'node:test';
import { KEYS, describes, keysym, lineStart, nodesWhere, unfinished, wireEvents, wireMessage } from './capture/qt-client.mjs';

const node = (role, name = '', children = []) => ({ role, name, children });

test('a request to KWin carries its size, its opcode and its padded text', () => {
  assert.equal(wireMessage(3, 0, 'abc', 'defg').toString('hex'), [
    '03000000', '00001c00', '04000000', '61626300', '05000000', '64656667', '00000000',
  ].join(''));
  // 1.5 as a number with eight bits after the point.
  assert.equal(wireMessage(3, 9, { fixed: 1.5 }, { fixed: -1 }).toString('hex'), '030000000900100080010000' + '00ffffff');
});

test('events are read as far as they have arrived', () => {
  const [first, second] = [wireMessage(2, 0, 7), wireMessage(4, 1)];
  const { events, rest } = wireEvents(Buffer.concat([first, second, first.subarray(0, 9)]));
  assert.deepEqual(events.map(({ object, opcode, body }) => [object, opcode, body.length]), [[2, 0, 4], [4, 1, 0]]);
  assert.equal(rest.length, 9);
});

test('a key is named or is one character', () => {
  assert.equal(keysym('Return'), KEYS.Return);
  assert.equal(keysym('@'), 0x40);
  assert.equal(keysym('å'), 0xe5);
  assert.equal(keysym('ő'), 0x01000151);
});

test('an item is found by its role and its name', () => {
  const tree = node('frame', 'Bånder', [node('panel', 'Albums', [node('push button', 'Play')]), node('link', 'Albums')]);
  assert.deepEqual(nodesWhere(tree, each => describes({ name: 'Albums' }, each)).map(({ role }) => role), ['panel', 'link']);
  assert.equal(nodesWhere(tree, each => describes({ role: 'push button', name: /^(Play|Resume)$/ }, each)).length, 1);
  assert.equal(nodesWhere(tree, each => describes({ role: 'push button', name: 'Pla' }, each)).length, 0);
});

test('a window with a notice, a dialog or an address in it is not photographed', () => {
  const clean = node('frame', 'Bånder', [node('push button', 'Notifications'), node('alert message', '')]);
  assert.deepEqual(unfinished(clean), []);
  const busy = node('frame', 'Bånder', [
    node('push button', '3 unread notifications'), node('dialog', 'Party recap'), node('notification', 'Offline'), node('label', 'maja@baander.app'),
  ]);
  assert.deepEqual(unfinished(busy), [
    'a dialog lies over the page', 'a notice lies over the page', 'the account has unread notifications', 'an email address is in view',
  ]);
});

test('a line of synced lyrics has the second it begins at', () => {
  assert.equal(lineStart('[00:19.44]Morning\n[01:02.50]Evening\n', 'Evening'), 62.5);
});
