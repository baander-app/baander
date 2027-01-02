import type { BrowserContext, Page, Route } from '@playwright/test'
import { lighthouse, type SampleText } from './sample-book'

export const BOOK_ID = 'sampleBook00000000001'
export const READER_PATH = `/reading/books/${BOOK_ID}/read`
const REVISION = '5f0c0a4be1d24b7f9a3c2e6d8b714c55'

export interface Place {
  section: number
  character: number
}

export interface PlaceReport extends Place {
  end: Place
  observedAt: string
}

export interface SampleMark {
  publicId: string
  kind: 'bookmark' | 'highlight'
  section: number
  start: number
  end: number | null
  text: string | null
  color: string | null
  note: string | null
}

export interface SampleOptions {
  text?: SampleText
  place?: Place | null
  marks?: SampleMark[]
  state?: string
  /** How often the server says that it still prepares the book. */
  preparing?: number
}

/** What the invented server knows and was asked. A test changes `refusing` and `failing` while it runs. */
export interface SampleServer {
  reports: PlaceReport[]
  marks: SampleMark[]
  /** Refuses every new mark. */
  refusing: boolean
  /** The files that are not there, as when their address has run out. */
  failing: Set<string>
  /** Whether the answer for such a file has no body, as one from a proxy can. */
  failsEmpty: boolean
  /** How often the address of the files was asked for. */
  filesAsked: number
  /** What the pages of the book asked for. */
  opened: string[]
}

const FILE_HEADERS = {
  'Content-Security-Policy': "default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin",
  'X-Content-Type-Options': 'nosniff',
  'X-Frame-Options': 'SAMEORIGIN',
}

const COVER = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 300" width="200" height="300"><rect width="200" height="300" fill="#17324d"/><circle cx="100" cy="100" r="38" fill="#f2c14e"/><path d="M90 138h20l14 110H76z" fill="#f5f1e6"/></svg>`

const page = (data: readonly unknown[], total = data.length) => ({
  data,
  meta: { current_page: 1, last_page: 1, per_page: 50, total },
})

/** The other books of the library, which can only be listed. */
const OTHERS = [
  { title: 'Havnen', authors: ['Ghita Nørby'], series: 'Kysten', seriesNumber: '2', year: 2021 },
  { title: 'Den lille pige med svovlstikkerne og andre fortællinger fra nytårsaften', authors: ['H. C. Andersen'], series: null, seriesNumber: null, year: 1845 },
  { title: 'Glaspusteren', authors: ['Ove Sprogøe', 'Bodil Udsen'], series: null, seriesNumber: null, year: null },
  { title: 'Stormfloden', authors: ['Dirch Passer'], series: 'Kysten', seriesNumber: '3', year: 2024, state: 'protected' },
]

/** Answers the routes of books for an invented library. Nothing leaves the browser. */
export async function serveSampleBooks(target: Page | BrowserContext, options: SampleOptions = {}): Promise<SampleServer> {
  const { text = lighthouse(), state = 'readable' } = options
  let { place = null, preparing = 0 } = options
  let readAt: string | null = null
  let added = 0
  const server: SampleServer = {
    reports: [],
    marks: options.marks ?? [],
    refusing: false,
    failing: new Set(),
    failsEmpty: false,
    filesAsked: 0,
    opened: [],
  }
  const { title, authors, language, rightToLeft, sections, chapters, files } = text
  const total = sections.reduce((sum, { length }) => sum + length, 0)
  const shareOf = ({ section, character }: Place) => (
    (sections.slice(0, section - 1).reduce((sum, { length }) => sum + length, 0) + character) / total
  )
  const chapterOf = ({ section, character }: Place) => chapters.findLast(({ place: start }) => (
    start !== null && (start.section < section || (start.section === section && start.character <= character))
  ))?.title ?? null
  const reading = () => ({ progress: place && shareOf(place), readAt, updatedAt: '2026-12-30T10:00:00Z' })
  const summary = () => ({
    publicId: BOOK_ID,
    title,
    authors,
    series: 'Kysten',
    seriesNumber: '1',
    year: 2019,
    publisher: 'Strandforlaget',
    language,
    coverUrl: '/api/images/sampleCover0000000001/file',
    state,
    loved: false,
    reading: reading(),
    libraryPublicId: 'sampleLibrary00000001',
  })
  const others = OTHERS.map((book, index) => ({
    ...summary(),
    publicId: `otherBook00000000000${index}`,
    reading: { progress: null, readAt: index === 1 ? '2026-12-01T10:00:00Z' : null, updatedAt: null },
    ...book,
    state: book.state ?? 'readable',
  }))
  const groups = (names: (book: { authors: string[]; series: string | null }) => (string | null)[]) => {
    const counted = new Map<string, number>()
    for (const name of [summary(), ...others].flatMap(names)) if (name) counted.set(name, (counted.get(name) ?? 0) + 1)

    return [...counted].sort().map(([name, bookCount]) => ({ name, bookCount, coverUrl: summary().coverUrl, authors: [] }))
  }
  const mark = (stored: SampleMark) => {
    const at = { section: stored.section, character: stored.start }

    return {
      ...stored,
      words: stored.kind === 'bookmark' ? `${plainText(stored.section).slice(stored.start, stored.start + 40)}…` : null,
      chapter: chapterOf(at),
      progress: shareOf(at),
      createdAt: '2026-12-30T10:00:00Z',
      updatedAt: '2026-12-30T10:00:00Z',
    }
  }
  const sorted = (marks: SampleMark[]) => marks.sort((one, other) => one.section - other.section || one.start - other.start)
  const refusal = (route: Route) => route.fulfill({ status: 500, json: { error: { code: 500, message: 'Internal error' } } })

  const putBookmark = (route: Route, at: Place) => {
    const stored = server.marks.find(({ kind, section, start }) => (
      kind === 'bookmark' && section === at.section && start === at.character
    ))
    const { note } = route.request().postDataJSON() as { note?: string }
    const changed: SampleMark = {
      publicId: stored?.publicId ?? `sampleBookmark${String(++added).padStart(7, '0')}`,
      kind: 'bookmark',
      section: at.section,
      start: at.character,
      end: null,
      text: null,
      color: null,
      note: note === undefined ? stored?.note ?? null : note || null,
    }
    server.marks = sorted([...server.marks.filter(other => other !== stored), changed])

    return route.fulfill({ json: { data: mark(changed) } })
  }
  const addHighlight = (route: Route) => {
    const sent = route.request().postDataJSON() as { section: number; start: number; end: number; color: string; note?: string }
    const stored: SampleMark = {
      ...sent,
      publicId: `sampleHighlight${String(++added).padStart(6, '0')}`,
      kind: 'highlight',
      text: plainText(sent.section).slice(sent.start, sent.end),
      note: sent.note || null,
    }
    server.marks = sorted([...server.marks, stored])

    return route.fulfill({ status: 201, json: { data: mark(stored) } })
  }
  const changeMark = (route: Route, id: string) => {
    if (route.request().method() === 'DELETE') {
      server.marks = server.marks.filter(({ publicId }) => publicId !== id)
      return route.fulfill({ status: 204 })
    }
    const { note, color } = route.request().postDataJSON() as { note?: string; color?: string }
    server.marks = server.marks.map(stored => stored.publicId === id
      ? { ...stored, color: color ?? stored.color, note: note === undefined ? stored.note : note || null }
      : stored)

    return route.fulfill({ json: { data: mark(server.marks.find(({ publicId }) => publicId === id)!) } })
  }

  /** The text of a section as its places count it. Pictures stand as one character. */
  function plainText(section: number): string {
    return String(files.get(`${section}.xhtml`)?.body ?? '')
      .replace(/^.*<body[^>]*>/s, '')
      .replace(/<svg.*?<\/svg>|<img[^>]*>/gs, '\uFFFC')
      .replace(/<[^>]+>/g, '')
      .replace(/\s+/g, ' ')
      .trim()
  }
  function findsOf(words: string) {
    return sections.flatMap((_, index) => {
      const section = index + 1
      const plain = plainText(section)

      return [...plain.matchAll(new RegExp(words, 'gi'))].map(({ index: start, 0: found }) => ({
        section,
        words: [[start, start + found.length]],
        chapter: chapterOf({ section, character: start }),
        progress: shareOf({ section, character: start }),
        line: [
          { text: `…${plain.slice(Math.max(0, start - 30), start)}`, match: false },
          { text: found, match: true },
          { text: `${plain.slice(start + found.length, start + found.length + 40)}…`, match: false },
        ],
      }))
    })
  }

  const answer = (route: Route) => {
    const request = route.request()
    const { pathname: path, searchParams } = new URL(request.url())
    const query = searchParams.get('q') ?? ''
    const isWrite = request.method() !== 'GET'

    const file = new RegExp(`^/api/books/files/${BOOK_ID}/${REVISION}/(.+)$`).exec(path)
    if (file) {
      server.opened.push(file[1])
      const found = server.failing.has(file[1]) ? undefined : files.get(file[1])

      return found
        ? route.fulfill({ headers: FILE_HEADERS, contentType: found.type, body: found.body })
        : route.fulfill({ status: 404, ...(server.failsEmpty ? {} : { json: { error: { code: 404, message: 'Not found' } } }) })
    }
    if (path.startsWith('/api/images/')) return route.fulfill({ contentType: 'image/svg+xml', body: COVER })
    if (path.startsWith('/api/libraries')) {
      return route.fulfill({
        json: page([{ publicId: 'sampleLibrary00000001', name: 'Books', slug: 'books', type: 'book', sortOrder: 1 }]),
      })
    }
    if (path === `/api/books/${BOOK_ID}/files`) {
      server.filesAsked++
      if (preparing-- > 0) {
        return route.fulfill({
          status: 503,
          headers: { 'Retry-After': '1' },
          json: { error: { code: 503, message: 'The book is being prepared.', details: { reason: 'book_not_ready' } } },
        })
      }

      return route.fulfill({
        json: { data: { url: `/api/books/files/${BOOK_ID}/${REVISION}/`, expiresAt: '2099-01-01T12:00:00Z', revision: REVISION } },
      })
    }
    if (path === `/api/books/${BOOK_ID}/position`) {
      const report = request.postDataJSON() as PlaceReport
      server.reports.push(report)
      const finished = shareOf(report.end) >= 1
      place = finished ? null : { section: report.section, character: report.character }
      readAt = finished ? report.observedAt : null

      return route.fulfill({ json: { data: { ...reading(), place } } })
    }
    if (isWrite && server.refusing) return refusal(route)
    const bookmark = /\/bookmarks\/(\d+)\/(\d+)$/.exec(path)
    if (bookmark) return putBookmark(route, { section: Number(bookmark[1]), character: Number(bookmark[2]) })
    if (path.endsWith('/highlights')) return addHighlight(route)
    const changed = /^\/api\/books\/marks\/(.+)$/.exec(path)
    if (changed) return changeMark(route, changed[1])
    if (path.endsWith('/marks')) return route.fulfill({ json: { data: server.marks.map(mark) } })
    if (path === '/api/user/book-marks') {
      const listed = server.marks.filter(({ note, text: words }) => `${note} ${words}`.toLowerCase().includes(query.toLowerCase()))

      return route.fulfill({ json: page(listed.map(stored => ({ ...mark(stored), book: summary() }))) })
    }
    if (path === `/api/books/${BOOK_ID}/search`) {
      const finds = findsOf(query)
      const from = (Number(searchParams.get('page')) - 1) * Number(searchParams.get('limit'))

      return route.fulfill({
        json: {
          data: finds.slice(from, from + Number(searchParams.get('limit'))),
          meta: {
            current_page: Number(searchParams.get('page')),
            last_page: Math.ceil(finds.length / Number(searchParams.get('limit'))),
            per_page: Number(searchParams.get('limit')),
            total: finds.length,
          },
        },
      })
    }
    if (path === '/api/books/search') {
      const finds = findsOf(query)

      return route.fulfill({
        json: page(finds.length === 0 ? [] : [{ book: summary(), passageCount: finds.length, finds: finds.slice(0, 3) }]),
      })
    }
    if (path === '/api/books/authors') return route.fulfill({ json: page(groups(({ authors: names }) => names)) })
    if (path === '/api/books/series') return route.fulfill({ json: page(groups(({ series }) => [series])) })
    if (path === '/api/user/continue-reading/books') return route.fulfill({ json: page(place ? [summary()] : []) })
    if (path === '/api/user/continue-reading') return route.fulfill({ json: page([]) })
    if (path === '/api/books') {
      const [author, series] = [searchParams.get('author'), searchParams.get('series')]
      const listed = [summary(), ...others].filter(book => (
        (!author || book.authors.includes(author)) && (!series || book.series === series)
        && `${book.title} ${book.authors.join(' ')} ${book.series}`.toLowerCase().includes(query.toLowerCase())
      ))

      return route.fulfill({ json: page(listed) })
    }
    if (path === `/api/books/${BOOK_ID}`) {
      return route.fulfill({
        json: {
          data: {
            ...summary(),
            reading: { ...reading(), place },
            description: 'A daughter goes north to the lighthouse that her father has not left for eleven years.',
            rightToLeft,
            revision: REVISION,
            characterCount: total,
            sections,
            chapters,
            backMatter: null,
            canDownload: true,
          },
        },
      })
    }

    return route.fulfill({ status: 404, json: { error: { code: 404, message: 'Not found' } } })
  }
  await target.route(url => url.pathname.startsWith('/api/'), route => (
    // A page that left takes its unanswered requests with it.
    answer(route).catch(() => undefined)
  ))

  return server
}
