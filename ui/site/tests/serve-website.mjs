import { spawn } from 'node:child_process';
import { createServer as createHttpServer, request } from 'node:http';
import { createServer } from 'node:net';
import { startHttpsProxy } from '../../../tests/browser/https-proxy.mjs';

const port = Number(process.argv[2]);
if (!Number.isInteger(port) || port < 1 || port > 65535) {
  throw new Error('A disposable website HTTPS port is required.');
}

const reservation = createServer();
await new Promise((resolve, reject) => {
  reservation.once('error', reject);
  reservation.listen(0, '127.0.0.1', resolve);
});
const phpPort = reservation.address().port;
await new Promise((resolve, reject) => reservation.close((error) => error ? reject(error) : resolve()));

// A request that names a byte offset in X-Baander-Split-At receives its HTML in two parts: the bytes
// before the offset at once, the rest when the page asks for them at /__split-release with the
// request's X-Baander-Split-Id. The layout stability spec asks after the first contentful paint, so
// that paint lands while the page is still arriving. A page that never asks gets the rest after ten
// seconds. Every other request passes through unchanged.
const held = new Map();
const splitter = createHttpServer((incoming, outgoing) => {
  const url = new URL(incoming.url ?? '/', 'https://website.baander.app');
  if (url.pathname === '/__split-release') {
    held.get(url.searchParams.get('id'))?.();
    outgoing.writeHead(204).end();
    return;
  }
  const upstream = request({
    host: '127.0.0.1', port: phpPort, method: incoming.method, path: incoming.url, headers: incoming.headers,
  }, (response) => {
    const offset = Number(incoming.headers['x-baander-split-at']);
    const id = incoming.headers['x-baander-split-id'];
    outgoing.writeHead(response.statusCode ?? 502, response.headers);
    if (!Number.isInteger(offset) || offset < 1 || typeof id !== 'string'
      || !String(response.headers['content-type']).startsWith('text/html')) {
      response.pipe(outgoing);
      return;
    }
    const chunks = [];
    response.on('data', (chunk) => chunks.push(chunk));
    response.once('end', () => {
      const body = Buffer.concat(chunks);
      outgoing.write(body.subarray(0, offset));
      const release = () => {
        clearTimeout(fallback);
        held.delete(id);
        outgoing.end(body.subarray(offset));
      };
      const fallback = setTimeout(release, 10_000);
      held.set(id, release);
    });
  });
  upstream.once('error', () => outgoing.destroy());
  incoming.pipe(upstream);
});
await new Promise((resolve, reject) => {
  splitter.once('error', reject);
  splitter.listen(0, '127.0.0.1', resolve);
});

const proxy = await startHttpsProxy({ hostname: 'website.baander.app', upstreamPort: splitter.address().port, port });
const php = spawn('php', [
  '-S', `127.0.0.1:${phpPort}`, '-t', 'var/website', 'scripts/website-router.php',
], { stdio: 'inherit' });
const close = () => {
  for (const release of held.values()) release();
  splitter.close();
  proxy.close().catch(console.error);
};
php.once('error', (error) => {
  console.error(error);
  process.exitCode = 1;
  close();
});
php.once('exit', (code) => {
  process.exitCode = code ?? 0;
  close();
});
for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => php.kill(signal));
}
