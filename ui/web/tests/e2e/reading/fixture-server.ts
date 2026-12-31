import type { Plugin, UserConfig } from 'vite'
import { fileURLToPath } from 'node:url'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { execFileSync } from 'node:child_process'

/**
 * Records the reports that a page sends as it leaves, which Playwright cannot intercept because their
 * page is gone. `GET /reported` lists them.
 */
function recordReports(): Plugin {
  const reports: unknown[] = []

  return {
    name: 'record-reports',
    configureServer(server) {
      server.middlewares.use((request, response, next) => {
        if (request.url === '/reported') {
          response.setHeader('Content-Type', 'application/json')
          response.end(JSON.stringify(reports))
        } else if (request.method === 'PUT' && request.url?.endsWith('/position')) {
          let body = ''
          request.on('data', chunk => { body += chunk })
          request.on('end', () => {
            reports.push(JSON.parse(body))
            response.end('{}')
          })
        } else {
          next()
        }
      })
    },
  }
}

const folder = (path: string) => fileURLToPath(new URL(path, import.meta.url))

/**
 * Serves the page of a reader over TLS, which signing needs.
 *
 * @param name the first part of the host, and the folder of the fixture
 */
export function fixtureServer(name: 'reading' | 'books', port: number): UserConfig {
  const host = `${name}.baander.app`
  const directory = mkdtempSync(join(tmpdir(), `baander-${name}-`))
  const key = join(directory, 'key.pem')
  const cert = join(directory, 'cert.pem')
  execFileSync('openssl', [
    'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert, '-days', '1',
    '-subj', `/CN=${host}`,
  ], { stdio: 'ignore' })

  return {
    root: folder(`../${name}`),
    cacheDir: join(directory, 'vite'),
    resolve: { alias: { '@': folder('../../../src') } },
    plugins: [recordReports(), {
      name: 'temporary-files',
      closeBundle() {
        rmSync(directory, { recursive: true, force: true })
      },
    }],
    // WebKit reaches the server through intercepted requests, which carry no WebSocket; no page reloads anyway.
    server: {
      host: '127.0.0.1',
      port,
      strictPort: true,
      allowedHosts: [host],
      hmr: false,
      https: { key: readFileSync(key), cert: readFileSync(cert) },
      fs: { allow: ['../../..', '../../../../shared', '../../../../book-view', '../../../../design-tokens'].map(folder).concat(directory) },
    },
  }
}
