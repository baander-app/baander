import type { Page, Route } from '@playwright/test'

const HOUR = 3_600_000
const NOT_BEGUN = { position: null, finishedAt: null, speed: null, updatedAt: null }

function book(publicId: string, title: string, changes: object = {}) {
  return {
    publicId,
    title,
    subtitle: null,
    authors: ['Bodil Kjer'],
    narrators: ['Dirch Passer'],
    series: null,
    seriesPlace: null,
    year: 2004,
    durationMs: 30 * HOUR,
    coverUrl: null,
    available: true,
    libraryPublicId: 'sampleLibrary00000001',
    listening: NOT_BEGUN,
    ...changes,
  }
}

type SampleBook = ReturnType<typeof book>

export const LONG_BOOK = 'sampleBook00000000001'
export const OTHER_BOOK = 'sampleBook00000000002'
const NEW_BOOK = 'sampleBook00000000003'

/** 30 hours in 600 chapters of 3 minutes; the member stopped in chapter 401, which begins after 20 hours. */
const CHAPTERS = Array.from({ length: 600 }, (_, index) => ({
  title: `Stretch ${index + 1}`,
  startMs: index * 180_000,
  endMs: (index + 1) * 180_000,
}))

const FILES = Array.from({ length: 120 }, (_, index) => ({
  publicId: `file-${index + 1}`,
  path: `Bodil Kjer/The Long Road/${String(index + 1).padStart(3, '0')}.mp3`,
  size: 14_000_000,
  durationMs: HOUR / 4,
  position: index + 1,
  condition: 'readable',
  available: true,
}))

/** A tall cover, twice as high as it is wide, whose edges are red. */
const TALL_COVER = `<svg xmlns="http://www.w3.org/2000/svg" width="200" height="400">
  <rect width="200" height="400" fill="#c00"/><rect x="10" y="10" width="180" height="380" fill="#124"/></svg>`

/** What the invented server was asked to change. A test sets what it refuses. */
export interface SampleServer {
  writes: { path: string; body: unknown }[]
  refusal: { status: number; message: string } | null
}

/** Answers the audiobook routes from two books, which the changes of a test alter. */
export async function serveSampleBooks(page: Page): Promise<SampleServer> {
  const server: SampleServer = { writes: [], refusal: null }
  let books: SampleBook[] = [
    book(LONG_BOOK, 'The Long Road', {
      coverUrl: '/api/images/tall/file',
      listening: {
        position: { file: 'file-81', offsetMs: 60_000, timeMs: 20 * HOUR + 60_000 },
        finishedAt: null,
        speed: null,
        updatedAt: '2026-12-20T10:00:00Z',
      },
    }),
    book(OTHER_BOOK, 'The Long Road, second half', { durationMs: 8 * HOUR }),
  ]
  const answer = (route: Route, data: unknown) => route.fulfill({ json: data })
  const list = (data: unknown[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length } })
  const details = (found: SampleBook) => ({
    ...found,
    publisher: null,
    description: null,
    asin: null,
    isbn: null,
    corrected: [],
    chapters: CHAPTERS,
    files: FILES,
  })

  await page.route(url => url.pathname.startsWith('/api/'), async (route) => {
    const request = route.request()
    const path = new URL(request.url()).pathname
    if (path === '/api/images/tall/file') return route.fulfill({ contentType: 'image/svg+xml', body: TALL_COVER })
    if (request.method() !== 'GET') {
      if (server.refusal) {
        const { status, message } = server.refusal
        return route.fulfill({ status, json: { error: { code: status, message } } })
      }
      server.writes.push({ path, body: request.postDataJSON() })
      if (path.endsWith('/finished')) {
        const listening = { ...NOT_BEGUN, finishedAt: '2026-12-21T10:00:00Z', updatedAt: '2026-12-21T10:00:00Z' }
        books = books.map(entry => path.includes(entry.publicId) ? { ...entry, listening } : entry)
        return answer(route, { data: listening })
      }
      return answer(route, { data: details(book(path.endsWith('/split') ? NEW_BOOK : LONG_BOOK, 'The Long Road')) })
    }
    if (path === '/api/audiobooks') return answer(route, list(books))
    if (path === '/api/user/continue-listening') {
      return answer(route, list(books.filter(({ listening }) => listening.position !== null)))
    }
    if (path === '/api/audiobooks/authors') {
      return answer(route, list([{ name: 'Bodil Kjer', bookCount: 2, coverUrl: null, authors: [] }]))
    }
    if (path === '/api/audiobooks/series') return answer(route, list([]))
    const found = books.find(({ publicId }) => path.endsWith(`/${publicId}`))

    return found ? answer(route, { data: details(found) }) : route.fulfill({ status: 404, json: {} })
  })

  return server
}
