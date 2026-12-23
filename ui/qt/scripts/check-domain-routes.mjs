/**
 * Fails when the Qt client names a route of the server. Routes belong to the client core, where every client finds
 * them; a screen reads and changes data by the core's names.
 *
 * Usage: node ui/qt/scripts/check-domain-routes.mjs
 */
import { readFileSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

/** @returns {string[]} file:line of each route in the screens and the sources */
export function routesIn(root) {
  const found = [];
  for (const directory of ['qml', 'src']) {
    for (const entry of readdirSync(join(root, directory), { recursive: true, withFileTypes: true })) {
      if (!entry.isFile() || !/\.(?:qml|js|cpp|h)$/.test(entry.name)) continue;
      const path = join(entry.parentPath, entry.name);
      readFileSync(path, 'utf8').split('\n').forEach((line, index) => {
        // The core's headers are in baander/client/api.
        if (/(?<!client)\/api\//.test(line)) found.push(`${relative(root, path).replaceAll('\\', '/')}:${index + 1}`);
      });
    }
  }
  return found.sort();
}

if (import.meta.main) {
  const routes = routesIn(fileURLToPath(new URL('..', import.meta.url)));
  for (const route of routes) {
    console.error(`${route} names a route. Add the operation to packages/baander-client-core and call it by its name.`);
  }
  if (routes.length > 0) process.exitCode = 1;
  else console.log('The Qt client names no route of the server.');
}
