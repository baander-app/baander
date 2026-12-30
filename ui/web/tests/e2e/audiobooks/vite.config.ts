import { defineConfig } from 'vite'
import { fileURLToPath } from 'node:url'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { execFileSync } from 'node:child_process'

const directory = mkdtempSync(join(tmpdir(), 'baander-audiobooks-'))
const key = join(directory, 'key.pem')
const cert = join(directory, 'cert.pem')
execFileSync('openssl', [
  'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert, '-days', '1',
  '-subj', '/CN=audiobooks.baander.app',
], { stdio: 'ignore' })

export default defineConfig({
  root: fileURLToPath(new URL('.', import.meta.url)),
  cacheDir: join(directory, 'vite'),
  resolve: {
    alias: {
      '@/features/player/services/spoken-controls': fileURLToPath(new URL('player.ts', import.meta.url)),
      '@': fileURLToPath(new URL('../../../src', import.meta.url)),
    },
  },
  plugins: [{
    name: 'temporary-files',
    closeBundle() {
      rmSync(directory, { recursive: true, force: true })
    },
  }],
  // WebKit reaches the server through intercepted requests, which carry no WebSocket; no page reloads anyway.
  server: {
    host: '127.0.0.1',
    port: 5190,
    strictPort: true,
    allowedHosts: ['audiobooks.baander.app'],
    hmr: false,
    https: { key: readFileSync(key), cert: readFileSync(cert) },
    fs: { allow: [fileURLToPath(new URL('../../..', import.meta.url)), fileURLToPath(new URL('../../../../shared', import.meta.url)), directory] },
  },
})
