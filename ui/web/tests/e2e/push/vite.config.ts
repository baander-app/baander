import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import { fixtureServer } from './fixture-server'

const folder = (path: string) => fileURLToPath(new URL(path, import.meta.url))
const cacheDir = mkdtempSync(join(tmpdir(), 'baander-push-'))

/** Serves the application itself from its sources, with a small server behind it. */
export default defineConfig({
  root: folder('../../..'),
  cacheDir,
  resolve: { alias: { '@': folder('../../../src') } },
  plugins: [fixtureServer(), {
    name: 'temporary-files',
    closeBundle() {
      rmSync(cacheDir, { recursive: true, force: true })
    },
  }],
  // A service worker needs a secure origin. All three browsers take the loopback for one, without a certificate.
  server: { host: '127.0.0.1', port: 5191, strictPort: true, hmr: false, fs: { strict: false } },
})
