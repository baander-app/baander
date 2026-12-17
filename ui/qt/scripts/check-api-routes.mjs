/**
 * Fails when a route, method, response status or field that ui/qt/api-routes.json names is missing
 * from openapi.json. A field is a dotted path from the request body or response schema; each step
 * resolves component references, merges allOf, oneOf and anyOf parts, and walks into array items.
 *
 * Usage: node ui/qt/scripts/check-api-routes.mjs [api-routes.json [openapi.json]]
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

function resolve(schema, spec) {
  if (schema?.$ref === undefined) return schema ?? {};
  const path = schema.$ref.replace(/^#\//, '').split('/');
  return resolve(path.reduce((node, key) => node?.[key], spec), spec);
}

/** The schemas a property name may be looked up in: the schema itself, its parts and its array items. */
function branches(schema, spec) {
  const resolved = resolve(schema, spec);
  return [
    resolved,
    ...['allOf', 'oneOf', 'anyOf'].flatMap(key => (resolved[key] ?? []).flatMap(part => branches(part, spec))),
    ...(resolved.items === undefined ? [] : branches(resolved.items, spec)),
  ];
}

function hasField(schemas, field, spec) {
  const [name, ...rest] = field.split('.');
  const children = schemas
    .flatMap(schema => branches(schema, spec))
    .flatMap(branch => (branch.properties?.[name] === undefined ? [] : [branch.properties[name]]));
  if (children.length === 0) return false;
  return rest.length === 0 || hasField(children, rest.join('.'), spec);
}

const schemasOf = body => Object.values(body?.content ?? {}).map(media => media.schema ?? {});

/** @returns {string[]} one line per route, method, status or field the manifest names and the spec lacks */
export function missing(manifest, spec) {
  return manifest.routes.flatMap(({ method, path, request = [], responses = {} }) => {
    const where = `${method.toUpperCase()} ${path}`;
    const route = spec.paths[path];
    if (route === undefined) return [`${where}: route is not in openapi.json`];
    const operation = route[method];
    if (operation === undefined) return [`${where}: method is not in openapi.json`];
    const requestSchemas = schemasOf(operation.requestBody);
    return [
      ...request.filter(field => !hasField(requestSchemas, field, spec))
        .map(field => `${where}: request field ${field} is not in openapi.json`),
      ...Object.entries(responses).flatMap(([status, fields]) => {
        if (operation.responses?.[status] === undefined) return [`${where}: ${status} response is not in openapi.json`];
        const schemas = schemasOf(resolve(operation.responses[status], spec));
        return fields.filter(field => !hasField(schemas, field, spec))
          .map(field => `${where}: ${status} response field ${field} is not in openapi.json`);
      }),
    ];
  });
}

if (import.meta.main) {
  const [manifestPath = fileURLToPath(new URL('../api-routes.json', import.meta.url)),
    specPath = fileURLToPath(new URL('../../../openapi.json', import.meta.url))] = process.argv.slice(2);
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
  const problems = missing(manifest, JSON.parse(readFileSync(specPath, 'utf8')));
  for (const problem of problems) console.error(problem);
  if (problems.length > 0) process.exitCode = 1;
  else console.log(`The ${manifest.routes.length} routes in api-routes.json match openapi.json.`);
}
