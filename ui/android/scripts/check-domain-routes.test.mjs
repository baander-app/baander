import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { routesIn } from './check-domain-routes.mjs';

function repositoryWith(files) {
  const root = mkdtempSync(join(tmpdir(), 'baander-domain-routes-'));
  for (const [name, text] of Object.entries(files)) {
    mkdirSync(dirname(join(root, name)), { recursive: true });
    writeFileSync(join(root, name), text);
  }
  return root;
}

test('every route in Kotlin is named with its line, and those of test servers are not', () => {
  const root = repositoryWith({
    'ui/android/app/src/main/kotlin/app/baander/library/Albums.kt': 'read("/api/albums/")\n\nread("/api/songs/$id")\n',
    'ui/android/app/src/main/kotlin/app/baander/library/Songs.kt': 'core.shown("library.songs")\n',
    'ui/android/app/src/test/kotlin/app/baander/TestServer.kt': 'answer("/api/albums/")\n',
    'packages/baander-client-core/kotlin/src/main/kotlin/app/baander/client/Core.kt': 'get("https://$host/api/devices")\n',
  });
  try {
    assert.deepEqual(routesIn(root), [
      'packages/baander-client-core/kotlin/src/main/kotlin/app/baander/client/Core.kt:1',
      'ui/android/app/src/main/kotlin/app/baander/library/Albums.kt:1',
      'ui/android/app/src/main/kotlin/app/baander/library/Albums.kt:3',
    ]);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test('the check fails on a route', () => {
  const root = repositoryWith({ 'ui/android/app/src/main/kotlin/Page.kt': 'read("/api/albums/")\n' });
  try {
    const script = join(root, 'ui/android/scripts/check-domain-routes.mjs');
    mkdirSync(dirname(script), { recursive: true });
    copyFileSync(fileURLToPath(new URL('check-domain-routes.mjs', import.meta.url)), script);
    assert.throws(() => execFileSync(process.execPath, [script], { stdio: 'pipe' }), error => {
      assert.equal(error.status, 1);
      assert.match(`${error.stderr}`, /Page\.kt:1 names a route/);
      return true;
    });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});
