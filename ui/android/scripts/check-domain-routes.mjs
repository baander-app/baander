/**
 * Fails when Kotlin names a route of the server. Routes belong to the client core, where every client finds them; a
 * page reads and changes data by the core's names.
 *
 * Usage: node ui/android/scripts/check-domain-routes.mjs
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

/** What ships, with the debug build's own pages. The servers in the tests answer at routes. */
const SOURCES = ['app', 'design', 'playback'].flatMap(module => ['main', 'debug'].map(set => `ui/android/${module}/src/${set}`))
  .concat('packages/baander-client-core/kotlin/src/main');

/** @returns {string[]} file:line of each route in the Kotlin and Java of the app */
export function routesIn(repository) {
  const found = [];
  for (const source of SOURCES.map(name => join(repository, name)).filter(existsSync)) {
    for (const entry of readdirSync(source, { recursive: true, withFileTypes: true })) {
      if (!entry.isFile() || !/\.(?:kt|java|xml)$/.test(entry.name)) continue;
      const path = join(entry.parentPath, entry.name);
      readFileSync(path, 'utf8').split('\n').forEach((line, index) => {
        if (/\/api\//.test(line)) found.push(`${relative(repository, path).replaceAll('\\', '/')}:${index + 1}`);
      });
    }
  }
  return found.sort();
}

if (import.meta.main) {
  const routes = routesIn(fileURLToPath(new URL('../../..', import.meta.url)));
  for (const route of routes) {
    console.error(`${route} names a route. Add the operation to packages/baander-client-core and call it by its name.`);
  }
  if (routes.length > 0) process.exitCode = 1;
  else console.log('The Android client names no route of the server.');
}
