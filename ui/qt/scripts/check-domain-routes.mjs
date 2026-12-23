/**
 * Fails when the Qt client names more routes of the server than domain-routes.json allows. Routes belong
 * to the client core, where every client finds them; a screen reads and changes data by the core's names.
 * The list holds the routes that are still here, per file, and only gets shorter.
 *
 * Usage: node ui/qt/scripts/check-domain-routes.mjs [--write]
 * --write takes lower counts over. It never raises one.
 */
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const client = fileURLToPath(new URL('..', import.meta.url));
const listPath = fileURLToPath(new URL('domain-routes.json', import.meta.url));

/** @returns {Record<string, number>} the number of routes in each source file that names one */
export function countRoutes(root) {
  const counts = {};
  for (const directory of ['qml', 'src']) {
    for (const entry of readdirSync(join(root, directory), { recursive: true, withFileTypes: true })) {
      if (!entry.isFile() || !/\.(?:qml|js|cpp|h)$/.test(entry.name)) continue;
      const path = join(entry.parentPath, entry.name);
      // The core's headers are in baander/client/api.
      const routes = readFileSync(path, 'utf8').match(/(?<!client)\/api\//g);
      if (routes !== null) counts[relative(root, path).replaceAll('\\', '/')] = routes.length;
    }
  }
  return Object.fromEntries(Object.entries(counts).sort(([a], [b]) => (a < b ? -1 : 1)));
}

/** @returns {string[]} one line per file whose count is not the one in the list */
export function differences(counts, allowed) {
  return [...new Set([...Object.keys(counts), ...Object.keys(allowed)])].sort().flatMap(file => {
    const [count, limit] = [counts[file] ?? 0, allowed[file] ?? 0];
    if (count > limit) return [`${file}: ${count} routes, ${limit} allowed. Add the operation to packages/baander-client-core and call it by its name.`];
    if (count < limit) return [`${file}: ${count} routes, ${limit} in the list. Run this script with --write.`];
    return [];
  });
}

if (import.meta.main) {
  const counts = countRoutes(client);
  const allowed = JSON.parse(readFileSync(listPath, 'utf8'));
  if (process.argv.includes('--write')) {
    for (const file of Object.keys(allowed)) {
      if (counts[file] === undefined) delete allowed[file];
      else allowed[file] = Math.min(allowed[file], counts[file]);
    }
    writeFileSync(listPath, `${JSON.stringify(allowed, null, 2)}\n`);
  }
  const problems = differences(counts, allowed);
  for (const problem of problems) console.error(problem);
  if (problems.length > 0) process.exitCode = 1;
  else console.log(`${Object.values(counts).reduce((sum, count) => sum + count, 0)} routes are left in ${Object.keys(counts).length} files of the Qt client.`);
}
