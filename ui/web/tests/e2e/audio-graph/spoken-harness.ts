import { readFileSync, mkdtempSync, rmSync } from 'node:fs'
import { createServer, type IncomingMessage, type Server, type ServerResponse } from 'node:http'
import type { AddressInfo } from 'node:net'
import { connect, type Socket } from 'node:net'
import { tmpdir } from 'node:os'
import { resolve } from 'node:path'
import type { Browser, BrowserType, Page } from '@playwright/test'
import { startHttpsProxy } from '../../../../../tests/browser/https-proxy.mjs'
import { analysisModule, bundleFixture } from './fixture-bundle'

const HOST = 'audio.baander.app'

export interface BookFile {
  id: string
  seconds: number
  type: string
  body: Buffer
  /** Sent without a length, as the server sends what it still converts. */
  progressive?: boolean
}

export interface Book {
  id: string
  files: BookFile[]
  chapters?: { title: string; start: number; end: number }[]
}

/** Serves the player with the books of a test, and answers as the server does for them. */
export class BookServer {
  private readonly books: Book[]
  private readonly temporary = mkdtempSync(resolve(tmpdir(), 'baander-books-'))
  private readonly server: Server = createServer((request, response) => this.handle(request, response))
  /** The browser's connections to the HTTPS address, which the server does not count among its own. */
  private readonly tunnels = new Set<Socket>()
  private script = ''
  private tls: Awaited<ReturnType<typeof startHttpsProxy>> | undefined

  constructor(books: Book[]) {
    this.books = books
  }

  get proxy(): string {
    return `http://127.0.0.1:${(this.server.address() as AddressInfo).port}`
  }

  get origin(): string {
    return this.tls?.origin ?? `http://${HOST}`
  }

  async start(secure: boolean): Promise<void> {
    this.script = await bundleFixture(new URL('./spoken-fixture.tsx', import.meta.url), this.temporary)
    await new Promise<void>(done => { this.server.listen(0, '127.0.0.1', done) })
    if (!secure) return
    this.tls = await startHttpsProxy({ hostname: HOST, upstreamPort: (this.server.address() as AddressInfo).port })
    this.server.on('connect', (request, socket, head) => {
      const target = new URL(this.origin)
      if (request.url !== target.host) {
        socket.destroy()
        return
      }
      const upstream = connect(Number(target.port), '127.0.0.1', () => {
        socket.write('HTTP/1.1 200 Connection Established\r\n\r\n')
        upstream.write(head)
        socket.pipe(upstream).pipe(socket)
      })
      this.tunnels.add(upstream)
      upstream.on('close', () => {
        this.tunnels.delete(upstream)
        socket.destroy()
      })
      socket.on('error', () => upstream.destroy())
      upstream.on('error', () => socket.destroy())
    })
  }

  async stop(): Promise<void> {
    for (const tunnel of this.tunnels) tunnel.destroy()
    this.server.closeAllConnections()
    await this.tls?.close()
    await new Promise(done => { this.server.close(done) })
    rmSync(this.temporary, { recursive: true })
  }

  private handle(request: IncomingMessage, response: ServerResponse): void {
    const url = new URL(request.url!, this.origin)
    const json = (body: unknown) => {
      response.setHeader('Content-Type', 'application/json')
      response.end(JSON.stringify(body))
    }
    if (url.pathname === '/') {
      response.setHeader('Content-Type', 'text/html')
      response.end('<!doctype html><title>Books</title><button>Start</button><div id="root"></div><script src="/fixture.js"></script>')
    } else if (url.pathname === '/fixture.js') {
      response.setHeader('Content-Type', 'application/javascript')
      response.end(this.script)
    } else if (url.pathname === '/live') {
      json({ status: 'alive', draining: false })
    } else if (url.pathname.startsWith('/api/spoken-items/')) {
      const book = this.books.find(({ id }) => id === url.pathname.split('/').at(-1))
      if (book === undefined) {
        response.writeHead(404).end()
        return
      }
      json({ data: describe(book) })
    } else if (url.pathname === '/api/stream/delivery') {
      let body = ''
      request.on('data', chunk => { body += chunk })
      request.on('end', () => {
        const { id } = JSON.parse(body) as { id: string }
        const progressive = this.file(id)?.progressive === true
        json({
          kind: progressive ? 'encoded' : 'original',
          reason: progressive ? 'audio_codec_unsupported' : null,
          url: `/api/stream/original/spoken?id=${id}`,
        })
      })
    } else if (url.pathname === '/api/stream/original/spoken') {
      this.send(this.file(url.searchParams.get('id')), request, response)
    } else if (url.pathname.endsWith('.js')) {
      response.setHeader('Content-Type', 'application/javascript')
      response.end(analysisModule(url.pathname))
    } else {
      response.writeHead(url.pathname.endsWith('.wasm') ? 200 : 404).end()
    }
  }

  private file(id: string | null): BookFile | undefined {
    return this.books.flatMap(({ files }) => files).find(file => file.id === id)
  }

  private send(file: BookFile | undefined, request: IncomingMessage, response: ServerResponse): void {
    if (file === undefined) {
      response.writeHead(404).end()
      return
    }
    response.setHeader('Content-Type', file.type)
    response.setHeader('Cache-Control', 'no-store')
    const { body } = file
    if (file.progressive) {
      response.setHeader('Accept-Ranges', 'none')
      response.write(body.subarray(0, body.length / 2))
      response.end(body.subarray(body.length / 2))
      return
    }
    response.setHeader('Accept-Ranges', 'bytes')
    const range = request.headers.range?.match(/^bytes=(\d+)-(\d*)$/)
    const start = range ? Number(range[1]) : 0
    const end = range?.[2] ? Math.min(Number(range[2]), body.length - 1) : body.length - 1
    response.writeHead(range ? 206 : 200, {
      ...(range ? { 'Content-Range': `bytes ${start}-${end}/${body.length}` } : {}),
      'Content-Length': end - start + 1,
    })
    response.end(body.subarray(start, end + 1))
  }
}

function describe({ id, files, chapters = [] }: Book) {
  const starts = files.map((_, index) => files.slice(0, index).reduce((sum, { seconds }) => sum + seconds, 0))

  return {
    publicId: id,
    title: 'The Lighthouse Keeper',
    byline: 'Ellen Winther',
    coverUrl: null,
    duration: files.reduce((sum, { seconds }) => sum + seconds, 0),
    files: files.map((file, index) => ({ publicId: file.id, start: starts[index], duration: file.seconds })),
    chapters,
  }
}

/** WebKit's GStreamer accepts no certificate of a test for media, so it gets the page without one. */
export const needsPlainHttp = (engine: BrowserType) => engine.name() === 'webkit'

/** A browser that reaches the host of the fixture through the test's own server, and nothing else. */
export function launchFor(engine: BrowserType, server: BookServer): Promise<Browser> {
  return engine.launch({
    proxy: { server: server.proxy },
    args: engine.name() === 'chromium' ? ['--autoplay-policy=no-user-gesture-required', '--mute-audio'] : undefined,
    firefoxUserPrefs: engine.name() === 'firefox'
      ? { 'media.autoplay.default': 0, 'media.autoplay.blocking_policy': 0, 'network.dns.disablePrefetch': true, 'network.dns.localDomains': HOST }
      : undefined,
  })
}

export async function openPlayer(browser: Browser, server: BookServer): Promise<Page> {
  const page = await browser.newPage({ ignoreHTTPSErrors: true })
  // A page without a certificate has no `randomUUID`.
  await page.addInitScript(() => {
    crypto.randomUUID ??= () => {
      const digits = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
      return `${digits.slice(0, 8)}-${digits.slice(8, 12)}-4${digits.slice(13, 16)}-8${digits.slice(17, 20)}-${digits.slice(20)}`
    }
  })
  await page.goto(server.origin)
  await page.waitForFunction(() => document.documentElement.dataset.ready === 'true')
  await page.getByRole('button', { name: 'Start' }).click()

  return page
}

/** Firefox starts an audio context only on a machine with an audio device, which CI runners have not. */
export function startsSound(page: Page): Promise<boolean> {
  return page.evaluate(async () => {
    const context = new AudioContext()
    const resumed = context.resume().then(() => true)
    const waited = new Promise<boolean>(resolve => { setTimeout(() => resolve(false), 2000) })
    const isStarted = await Promise.race([resumed, waited])
    context.close().catch(() => undefined)
    return isStarted
  })
}

export const mp3Fixture = () => readFileSync(new URL('./fixtures/tone-4s.mp3', import.meta.url))
