import { readFile } from 'node:fs/promises'
import { createServer, type ServerResponse } from 'node:http'
import { build } from 'esbuild'
import { chapter } from './chapters.ts'

/** Serves a page with the policy of the web app, and the sample book as the server sends the files of a book. */

const PORT = Number(process.env.PORT ?? 5196)
const PACKAGE = `${import.meta.dirname}/../..`
const FILES = '/api/books/files/sample/1798700400/signature/'

const COMMON = { 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'strict-origin-when-cross-origin', 'Cache-Control': 'no-store' }
const APP_PAGE = {
  ...COMMON,
  'Content-Type': 'text/html; charset=utf-8',
  'X-Frame-Options': 'DENY',
  'Content-Security-Policy': [
    "default-src 'self'",
    "script-src 'self' 'nonce-test' 'wasm-unsafe-eval'",
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob: https:",
    "font-src 'self' data:",
    "connect-src 'self'",
    "worker-src 'self' blob:",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
  ].join('; '),
}
const BOOK_FILE = {
  ...COMMON,
  'X-Frame-Options': 'SAMEORIGIN',
  'Content-Security-Policy': "default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin",
}
const TYPES: Readonly<Record<string, string>> = {
  xhtml: 'application/xhtml+xml',
  css: 'text/css',
  svg: 'image/svg+xml',
  woff2: 'font/woff2',
}

const { outputFiles: [script] } = await build({
  entryPoints: [`${import.meta.dirname}/page.ts`],
  bundle: true,
  format: 'esm',
  target: 'es2023',
  write: false,
})

const PAGE = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width">
  <title>Book</title>
  <style>
    @font-face { font-family: "Reader Sans"; src: url("/font.woff2") format("woff2"); font-weight: 100 900 }
    html, body { height: 100%; margin: 0; background: #d9dde3 }
    html[data-mood="dark"], html[data-mood="dark"] body { background: #17181c }
    main { height: 100% }
  </style>
</head>
<body><main></main><script type="module" src="/page.js"></script></body>
</html>`

const FONT = `${PACKAGE}/node_modules/@fontsource-variable/geist-mono/files/geist-mono-latin-wght-normal.woff2`

function longSection(): string {
  const words = 'Den lille pige med svovlstikkerne gik i sneen og ingen havde købt noget af hende hele dagen'.split(' ')
  const paragraphs: string[] = []
  let count = 0
  let next = 0
  while (count < 300_000) {
    const length = 200 + (next * 7919) % 900
    let text = ''
    while (text.length < length) text += `${words[next++ % words.length]} `
    paragraphs.push(`<p>${text.trim()}</p>`)
    count += text.length
  }

  return `<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="da"><head><title>Lang</title>`
    + `<link rel="stylesheet" href="s/1.css"/></head><body>${paragraphs.join('\n')}</body></html>`
}

const long = longSection()
/** Requests for a file of the book that has to fail or to wait, for as often as the test says. */
const failures = new Map<string, number>()
/** Files that are answered without a word, as a proxy may do it. */
const EMPTY: Readonly<Record<string, number>> = { '98.xhtml': 404, '99.xhtml': 503 }

async function sendFile(name: string, response: ServerResponse): Promise<void> {
  const left = failures.get(name) ?? 0
  if (left > 0) {
    failures.set(name, left - 1)
    response.writeHead(503, { ...COMMON, 'Retry-After': '2', 'Content-Type': 'application/json' }).end('{"code":"book_busy"}')
    return
  }
  if (EMPTY[name]) {
    response.writeHead(EMPTY[name]).end()
    return
  }
  const isPlain = /^(?:\d+\.xhtml|[sr]\/\d+\.\w+)$/.test(name)
  const made = name === '8.xhtml' ? long : chapter(name)
  const body = made
    ? Buffer.from(made)
    : name === 'r/1.woff2'
      ? await readFile(FONT)
      : isPlain ? await readFile(`${PACKAGE}/tests/sample-book/${name}`).catch(() => null) : null
  if (!body) {
    response.writeHead(404, COMMON).end()
    return
  }
  response.writeHead(200, { ...BOOK_FILE, 'Content-Type': TYPES[name.split('.').at(-1) ?? ''] ?? 'application/octet-stream' })
  response.end(body)
}

/** Another address, which only the hostile section names. */
const outside: string[] = []
createServer((request, response) => {
  outside.push(request.url ?? '')
  response.end()
}).listen(5198, '127.0.0.1')

createServer(async (request, response) => {
  const { pathname, searchParams } = new URL(request.url ?? '/', 'http://127.0.0.1')
  if (pathname === '/') response.writeHead(200, APP_PAGE).end(PAGE)
  else if (pathname === '/page.js') response.writeHead(200, { ...COMMON, 'Content-Type': 'text/javascript' }).end(script.contents)
  else if (pathname === '/fonts.css' && request.headers.referer?.includes('fonts')) {
    response.writeHead(200, { ...COMMON, 'Content-Type': 'text/css' })
      .end('@font-face { font-family: "App Sans"; src: url("font.woff2") format("woff2") }')
  } else if (pathname === '/font.woff2') response.writeHead(200, { ...COMMON, 'Content-Type': 'font/woff2' }).end(await readFile(FONT))
  else if (pathname === '/fail') {
    failures.set(searchParams.get('name') ?? '', Number(searchParams.get('times')))
    response.writeHead(204).end()
  } else if (pathname === '/outside') response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(outside))
  else if (pathname.startsWith(FILES)) await sendFile(pathname.slice(FILES.length), response)
  else if (/^\/(?:host\.html|host\.js)$/.test(pathname)) {
    const type = pathname.endsWith('.js') ? 'text/javascript' : 'text/html; charset=utf-8'
    response.writeHead(200, { ...COMMON, 'Content-Type': type }).end(await readFile(`${PACKAGE}/dist${pathname}`))
  } else response.writeHead(404, COMMON).end()
}).listen(PORT, '127.0.0.1')
