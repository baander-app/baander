import assert from 'node:assert/strict';
import { mock, test } from 'node:test';

const switches = new Map<string, string | undefined>();
let disabled = 0;

mock.module('electron', {
  exports: {
    app: {
      commandLine: {
        appendSwitch: (name: string, value?: string) => switches.set(name, value),
      },
      disableHardwareAcceleration: () => {
        disabled++;
      },
    },
  },
});

const { setCliFlags } = await import('../src/main/flags.ts');

function start(hardwareAcceleration: boolean) {
  switches.clear();
  disabled = 0;
  setCliFlags({ hardwareAcceleration });
}

test('the GPU stays available: no start sets the disable-gpu switch', () => {
  for (const hardwareAcceleration of [true, false]) {
    start(hardwareAcceleration);
    assert.ok(switches.size > 0, 'the start sets its other switches');
    assert.equal(switches.has('disable-gpu'), false, `hardware acceleration ${hardwareAcceleration}`);
  }
});

test('hardware acceleration is disabled only when the setting turns it off', () => {
  start(true);
  assert.equal(disabled, 0);

  start(false);
  assert.equal(disabled, 1);
});
