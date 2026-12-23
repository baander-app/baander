import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { missing, unlisted } from './check-api-routes.mjs';

const script = fileURLToPath(new URL('check-api-routes.mjs', import.meta.url));
const openapi = JSON.parse(readFileSync(fileURLToPath(new URL('../../../openapi.json', import.meta.url)), 'utf8'));

const deviceAuthorization = fields => ({
  routes: [{ method: 'post', path: '/api/oauth/device/authorize', request: fields, responses: { 200: ['user_code', 'verification_uri_complete'] } }],
});

function run(manifest) {
  const directory = mkdtempSync(join(tmpdir(), 'baander-api-routes-'));
  try {
    const path = join(directory, 'api-routes.json');
    writeFileSync(path, JSON.stringify(manifest));
    return spawnSync(process.execPath, [script, path], { encoding: 'utf8' });
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

test('the client manifest matches openapi.json', () => {
  const result = spawnSync(process.execPath, [script], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
});

test('a request field openapi.json lacks fails the check and is named', () => {
  const result = run(deviceAuthorization(['client_id', 'scope', 'unexpected_field']));
  assert.equal(result.status, 1);
  assert.equal(result.stderr, 'POST /api/oauth/device/authorize: request field unexpected_field is not in openapi.json\n');
});

test('response fields resolve through component references', () => {
  assert.deepEqual(missing(deviceAuthorization(['client_id']), openapi), []);
  const manifest = deviceAuthorization(['client_id']);
  manifest.routes[0].responses[200].push('qr_code');
  assert.deepEqual(missing(manifest, openapi), ['POST /api/oauth/device/authorize: 200 response field qr_code is not in openapi.json']);
});

test('a missing route, method or response status is named', () => {
  const manifest = {
    routes: [
      { method: 'post', path: '/api/oauth/device/token', request: [], responses: {} },
      { method: 'get', path: '/api/oauth/token', request: [], responses: {} },
      { method: 'post', path: '/api/oauth/token', request: [], responses: { 201: [] } },
    ],
  };
  assert.deepEqual(missing(manifest, openapi), [
    'POST /api/oauth/device/token: route is not in openapi.json',
    'GET /api/oauth/token: method is not in openapi.json',
    'POST /api/oauth/token: 201 response is not in openapi.json',
  ]);
});

test('a dotted field walks into nested objects, arrays and allOf parts', () => {
  const spec = {
    paths: { '/api/albums': { get: { responses: { 200: { content: { 'application/json': { schema: { $ref: '#/components/schemas/Page' } } } } } } } },
    components: {
      schemas: {
        Page: { allOf: [{ $ref: '#/components/schemas/Paging' }, { properties: { data: { type: 'array', items: { $ref: '#/components/schemas/Album' } } } }] },
        Paging: { properties: { total: { type: 'integer' } } },
        Album: { properties: { artist: { properties: { name: { type: 'string' } } } } },
      },
    },
  };
  const manifest = fields => ({ routes: [{ method: 'get', path: '/api/albums', request: [], responses: { 200: fields } }] });
  assert.deepEqual(missing(manifest(['total', 'data.artist.name']), spec), []);
  assert.deepEqual(missing(manifest(['data.artist.id']), spec), ['GET /api/albums: 200 response field data.artist.id is not in openapi.json']);
});

test('a route that the core asks for and the manifest lacks is named', () => {
  const manifest = { routes: [{ method: 'patch', path: '/api/playlists/{publicId}' }, { method: 'get', path: '/api/movies/' }] };
  assert.deepEqual(unlisted(manifest, `
    routes.write("playlists.rename", "PATCH", "/api/playlists/{playlistId}");
    request.path = "/api/playlists/" + percentEncoded(id);
    request.path = "/api/movies/?limit=100&sort=title_asc";
  `), []);
  assert.deepEqual(unlisted(manifest, `
    routes.write("playlists.remove", "DELETE", "/api/playlists/{playlistId}");
    request.path = "/api/movies/" + percentEncoded(id) + "/credits";
    request.path = "/api/series";
  `), ['DELETE /api/playlists/{playlistId}', '/api/series']);
});
