/**
 * Fails when a route, method, response status or field that api-routes.json names is missing from
 * openapi.json, and when a source of the client core asks for a route that api-routes.json does not
 * name. A field is a dotted path from the request body or response schema; each step resolves component
 * references, merges allOf, oneOf and anyOf parts, and walks into array items.
 *
 * Usage: node packages/baander-client-core/scripts/check-api-routes.mjs [api-routes.json [openapi.json]]
 * With another list the sources are left out.
 */
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

/** The socket and the addresses of media, which openapi.json does not describe. */
const NOT_DESCRIBED = ['/api/ws', '/api/transcode/'];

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

/**
 * A literal that ends with a slash may be the beginning of a route, to which the code adds an id.
 *
 * @param {string} source C++ code
 * @returns {string[]} each route that the code asks for and the manifest does not name, with its method where it stands before the route
 */
export function unlisted(manifest, source) {
  const shape = path => path.replace(/\{[^}]*\}/g, '{}');
  const routes = manifest.routes.map(({ method, path }) => ({ method: method.toUpperCase(), path: shape(path) }));
  return [...source.matchAll(/(?:"(GET|POST|PUT|PATCH|DELETE)",\s*)?"(\/api\/[^"?]*)[^"]*"/g)].flatMap(([, method, path]) => {
    const asked = shape(path);
    const known = NOT_DESCRIBED.includes(path) || routes.some(route => (method === undefined || route.method === method)
      && (route.path === asked || (asked.endsWith('/') && route.path.startsWith(`${asked}{}`))));
    return known ? [] : [method === undefined ? path : `${method} ${path}`];
  });
}

if (import.meta.main) {
  const [manifestPath = fileURLToPath(new URL('../api-routes.json', import.meta.url)),
    specPath = fileURLToPath(new URL('../../../openapi.json', import.meta.url))] = process.argv.slice(2);
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
  const sources = fileURLToPath(new URL('../src', import.meta.url));
  const problems = [
    ...missing(manifest, JSON.parse(readFileSync(specPath, 'utf8'))),
    ...(process.argv.length > 2 ? [] : readdirSync(sources, { recursive: true })).filter(file => /\.(?:cpp|h)$/.test(file))
      .flatMap(file => unlisted(manifest, readFileSync(join(sources, file), 'utf8')).map(route => `src/${file}: ${route} is not in api-routes.json`)),
  ];
  for (const problem of problems) console.error(problem);
  if (problems.length > 0) process.exitCode = 1;
  else console.log(`The ${manifest.routes.length} routes in api-routes.json match openapi.json.`);
}
