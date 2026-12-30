import { test as base, expect } from '@playwright/test'
import { createServer } from 'node:https'
import type { ServerResponse } from 'node:http'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { analysisModule, bundleFixture, wave } from './fixture-bundle'

export const test = base.extend<Record<never, never>, { origin: string }>({
  origin: [async ({ browserName }, provide) => {
    if (browserName !== 'chromium') throw new Error('Native media regression requires Chromium')
    const temporary = mkdtempSync(resolve(tmpdir(), 'baander-media-'))
    let server: ReturnType<typeof createServer> | undefined
    try {
      const key = resolve(temporary, 'key.pem'), cert = resolve(temporary, 'cert.pem')
      execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert, '-days', '1', '-subj', '/CN=audio.baander.app'], { stdio: 'ignore' })
      const script = await bundleFixture(new URL('./playback-fixture.tsx', import.meta.url), temporary)
      const waves = [wave(4, 440), wave(5, 660), wave(6, 880)]
      // A longer track: its first three seconds at once, so playback starts promptly, then the rest
      // at 1.25x real time, so a cut finds much of it unbuffered.
      const long = wave(20, 330)
      const slowStreams = new Set<ServerResponse>()
      // While down, the fixture answers liveness and streams as nginx does for a stopped web container.
      let down = false
      const sendSlowly = (response: ServerResponse, start: number, end: number) => {
        let offset = Math.min(end + 1, start + 96_000)
        response.write(long.subarray(start, offset))
        slowStreams.add(response)
        const timer = setInterval(() => {
          const next = Math.min(end + 1, offset + 5000)
          response.write(long.subarray(offset, next))
          offset = next
          if (offset > end) {
            clearInterval(timer)
            slowStreams.delete(response)
            response.end()
          }
        }, 250)
        response.on('close', () => {
          clearInterval(timer)
          slowStreams.delete(response)
        })
      }
      server = createServer({ key: readFileSync(key), cert: readFileSync(cert) }, (request, response) => {
        const url = new URL(request.url!, 'https://audio.baander.app')
        if (url.pathname === '/fixture/server') {
          down = url.searchParams.get('state') === 'down'
          // A stopping server cuts its streams without a terminating chunk.
          if (down) for (const stream of slowStreams) stream.socket?.destroy()
          response.end()
        } else if (url.pathname === '/live') {
          if (down) { response.writeHead(502); response.end(); return }
          response.setHeader('Content-Type', 'application/json')
          response.end('{"status":"alive","draining":false}')
        } else if (url.pathname === '/api/stream/track' && url.searchParams.get('id') === 'long') {
          if (down) { response.writeHead(502); response.end(); return }
          response.setHeader('Content-Type', 'audio/wav'); response.setHeader('Accept-Ranges', 'bytes')
          const range = request.headers.range?.match(/bytes=(\d+)-(\d*)/)
          const start = range ? Number(range[1]) : 0, end = range?.[2] ? Number(range[2]) : long.length - 1
          if (range) response.writeHead(206, { 'Content-Range': `bytes ${start}-${end}/${long.length}`, 'Content-Length': end - start + 1 })
          else response.setHeader('Content-Length', long.length)
          sendSlowly(response, start, end)
        } else if (url.pathname === '/api/songs/') {
          // The catalogue answers the runner's queue lookup; every fixture track is playable.
          const lengths: Record<string, number> = { first: 4, second: 5, third: 6, long: 20 }
          const ids = (url.searchParams.get('publicIds') ?? '').split(',').filter(id => id in lengths)
          response.setHeader('Content-Type', 'application/json')
          response.end(JSON.stringify({
            data: ids.map(id => ({ publicId: id, title: id, available: true, length: lengths[id] })),
            meta: { next_cursor: null, prev_cursor: null, has_next_page: false, has_previous_page: false, total: ids.length, per_page: ids.length },
          }))
        } else if (url.pathname === '/api/stream/delivery' && request.method === 'POST') {
          // Delivery negotiation offers the original file until the browser reports it cannot play it.
          let body = ''
          request.setEncoding('utf8')
          request.on('data', chunk => { body += chunk })
          request.on('end', () => {
            const delivery = JSON.parse(body) as { id: string; sourcePlaybackFailed?: boolean }
            response.setHeader('Content-Type', 'application/json')
            response.end(JSON.stringify(delivery.sourcePlaybackFailed
              ? { kind: 'encoded', reason: 'browser_rejected_source', url: null }
              : { kind: 'original', reason: null, url: `/api/stream/track?id=${encodeURIComponent(delivery.id)}` }))
          })
        } else if (url.pathname === '/fixture.js') {
          response.setHeader('Content-Type', 'application/javascript')
          response.end(script)
        } else if (url.pathname === '/api/stream/track') {
          const data = waves[['first', 'second', 'third'].indexOf(url.searchParams.get('id')!)]
          if (!data) { response.writeHead(404); response.end(); return }
          response.setHeader('Content-Type', 'audio/wav'); response.setHeader('Accept-Ranges', 'bytes')
          const range = request.headers.range?.match(/bytes=(\d+)-(\d*)/)
          if (range) {
            const start = Number(range[1]), end = range[2] ? Number(range[2]) : data.length - 1
            response.writeHead(206, { 'Content-Range': `bytes ${start}-${end}/${data.length}`, 'Content-Length': end - start + 1 })
            response.end(data.subarray(start, end + 1))
          } else { response.setHeader('Content-Length', data.length); response.end(data) }
        } else if (url.pathname.endsWith('.js')) {
          response.setHeader('Content-Type', 'application/javascript')
          response.end(analysisModule(url.pathname))
        } else if (url.pathname.endsWith('.wasm')) response.end('')
        else response.end('<!doctype html><title>Native playback regression</title><div id="root"></div><script src="/fixture.js"></script>')
      })
      await new Promise<void>((resolve, reject) => { server!.once('error', reject); server!.listen(0, '127.0.0.1', resolve) })
      const address = server.address()
      if (!address || typeof address === 'string') throw new Error('Missing local address')
      await provide(`https://audio.baander.app:${address.port}`)
    } finally {
      if (server?.listening) await new Promise<void>(resolve => server!.close(() => resolve()))
      rmSync(temporary, { recursive: true })
    }
  }, { scope: 'worker' }],
  browser: async ({ playwright }, provide) => {
    const browser = await playwright.chromium.launch({ args: ['--host-resolver-rules=MAP audio.baander.app 127.0.0.1', '--no-proxy-server', '--autoplay-policy=no-user-gesture-required'] })
    try { await provide(browser) } finally { await browser.close() }
  },
  context: async ({ browser }, provide) => {
    const context = await browser.newContext({ ignoreHTTPSErrors: true })
    try { await provide(context) } finally { await context.close() }
  },
})
export { expect }
