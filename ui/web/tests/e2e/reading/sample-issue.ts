import type { BrowserContext, Page, Route } from '@playwright/test'
import { sampleComicPage } from './sample-comic'
import { samplePage, sampleWords, type PageSize } from './sample-page'

export const ISSUE_ID = 'sampleIssue0000000001'
export const NEXT_ISSUE_ID = 'sampleIssue0000000002'
export const ISSUE_PATH = `/reading/issues/${ISSUE_ID}`

export const A4: PageSize = [595, 842]
const WIDE: PageSize = [1190, 842]
/** The pages of a comic are measured in pixels. */
const COMIC_PAGE: PageSize = [1200, 1800]
const WIDE_COMIC_PAGE: PageSize = [2400, 1800]

export interface PositionReport {
  page: number
  observedAt: string
}

export interface PictureRequest {
  page: number
  width: number
}

/** What the invented server knows and was asked. A test changes `failing` and `delay` while it runs. */
export interface SampleServer {
  reports: PositionReport[]
  pictures: PictureRequest[]
  failing: Set<number>
  delay: number
  marks: SampleMark[]
  /** The most small pictures that were on their way at once. */
  smallAtOnce: number
  /** The pages whose words were given. */
  wordsGiven: number[]
  /** Refuses every new mark. */
  refusing: boolean
}

export interface SampleMark {
  /** Given for a highlight. A bookmark is known by its page. */
  id?: string
  page: number
  note: string | null
  text?: string
  color?: string
  lines?: number[][]
}

export interface SampleIssue {
  pageCount?: number
  widePages?: number[]
  state?: string
  readPage?: number | null
  hasText?: boolean
  marks?: SampleMark[]
  /** A comic with a number and a story, in the place of the weekly. */
  comic?: boolean
  rightToLeft?: boolean
}

/** The width of the pictures in the overview. */
export const SMALL = 240

/** The pages on which every search finds its words. */
const FOUND_PAGES = [4, 9]
const FOUND_LINE = [
  { text: '…all winter. The ', match: false },
  { text: 'harbour', match: true },
  { text: ' library opens its reading room again after a winter of repairs, and the ', match: false },
  { text: 'harbourmaster', match: true },
  { text: ' cuts the ribbon at noon…', match: false },
]

/** Answers the reading routes for one invented issue. Nothing leaves the browser. */
export async function serveSampleIssue(target: Page | BrowserContext, issue: SampleIssue = {}): Promise<SampleServer> {
  const { pageCount = 12, widePages = [], state = 'readable', comic = false, rightToLeft = false } = issue
  const { hasText = !comic } = issue
  const kind = comic ? 'comic' : 'magazine'
  const [upright, wide] = comic ? [COMIC_PAGE, WIDE_COMIC_PAGE] : [A4, WIDE]
  const sizes = Array.from({ length: pageCount }, (_, index) => widePages.includes(index + 1) ? wide : upright)
  const server: SampleServer = {
    reports: [],
    pictures: [],
    failing: new Set(),
    delay: 0,
    marks: issue.marks ?? [],
    smallAtOnce: 0,
    wordsGiven: [],
    refusing: false,
  }
  let smallOnTheirWay = 0
  let readPage = issue.readPage ?? null
  const summary = () => ({
    publicId: ISSUE_ID,
    publication: { publicId: 'samplePublication0001', title: comic ? 'Sample Tales' : 'Sample Weekly', rightToLeft, language: comic ? null : 'en' },
    kind,
    designation: comic
      ? { date: null, week: null, number: 12, year: 2019, name: 'The Long Night at the End of the Harbour' }
      : { date: '2026-12-17', week: 51, number: null, year: 2026, name: null },
    pageCount,
    coverUrl: null,
    state,
    reading: { page: readPage, readAt: null, updatedAt: null },
    libraryPublicId: 'sampleLibrary00000001',
  })
  /** @param step how many issues it stands behind this one */
  const neighbour = (publicId: string, step: number) => ({
    publicId,
    kind,
    designation: comic
      ? { date: null, week: null, number: 12 + step, year: 2019, name: null }
      : { date: null, week: 51 + step, number: null, year: 2026, name: null },
  })
  let highlights = 0
  const mark = ({ id, page, note, text = undefined, color = undefined, lines = undefined }: SampleMark) => ({
    publicId: id ?? `sampleMark${String(page).padStart(11, '0')}`,
    kind: id ? 'highlight' : 'bookmark',
    page,
    note,
    text: text ?? null,
    color: color ?? null,
    lines: lines ?? null,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
  })
  const changeMark = (route: Route, page: number) => {
    if (server.refusing) return route.fulfill({ status: 500, json: { error: { code: 500, message: 'Internal error' } } })
    const stored = server.marks.find(other => other.page === page && !other.id)
    server.marks = server.marks.filter(other => other !== stored)
    if (route.request().method() === 'DELETE') return route.fulfill({ status: 204 })
    const { note } = route.request().postDataJSON() as { note?: string }
    const changed = { page, note: note === undefined ? stored?.note ?? null : note || null }
    server.marks = [...server.marks, changed].sort((one, other) => one.page - other.page)

    return route.fulfill({ json: { data: mark(changed) } })
  }
  const addHighlight = (route: Route) => {
    if (server.refusing) return route.fulfill({ status: 500, json: { error: { code: 500, message: 'Internal error' } } })
    const sent = route.request().postDataJSON() as Omit<SampleMark, 'id'>
    const added = { ...sent, note: sent.note || null, id: `sampleHighlight${String(++highlights).padStart(6, '0')}` }
    server.marks = [...server.marks, added].sort((one, other) => one.page - other.page)

    return route.fulfill({ status: 201, json: { data: mark(added) } })
  }
  const changeHighlight = (route: Route, id: string) => {
    if (route.request().method() === 'DELETE') {
      server.marks = server.marks.filter(stored => stored.id !== id)
      return route.fulfill({ status: 204 })
    }
    const changes = route.request().postDataJSON() as Partial<SampleMark>
    server.marks = server.marks.map(stored => (
      stored.id === id ? { ...stored, ...changes, note: changes.note === undefined ? stored.note : changes.note || null } : stored
    ))

    return route.fulfill({ json: { data: mark(server.marks.find(stored => stored.id === id)!) } })
  }
  const found = FOUND_PAGES.map(number => ({ page: number, line: FOUND_LINE }))

  const answer = async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const picture = /\/pages\/(\d+)$/.exec(url.pathname)
    if (picture) {
      const number = Number(picture[1])
      const width = Number(url.searchParams.get('width'))
      server.pictures.push({ page: number, width })
      if (width === SMALL) server.smallAtOnce = Math.max(server.smallAtOnce, ++smallOnTheirWay)
      if (server.delay > 0) await new Promise(resolve => { setTimeout(resolve, server.delay) })
      if (width === SMALL) smallOnTheirWay--
      if (server.failing.has(number)) return route.fulfill({ status: 500, json: {} })

      const drawPage = comic ? sampleComicPage : samplePage

      return route.fulfill({ contentType: 'image/svg+xml', body: drawPage(number, sizes[number - 1], rightToLeft) })
    }
    const words = /\/pages\/(\d+)\/words$/.exec(url.pathname)
    if (words) {
      const number = Number(words[1])
      const listed = sampleWords(number, sizes[number - 1], url.searchParams.get('q') ?? '')

      await route.fulfill({
        json: { data: { page: number, matches: Math.max(0, ...listed.map(({ match }) => match ?? 0)), words: listed } },
      })
      server.wordsGiven.push(number)
      return
    }
    if (url.pathname.endsWith('/highlights')) return addHighlight(route)
    const changed = /\/api\/reading\/marks\/(.+)$/.exec(url.pathname)
    if (changed) return changeHighlight(route, changed[1])
    const bookmark = /\/bookmarks\/(\d+)$/.exec(url.pathname)
    if (bookmark) return changeMark(route, Number(bookmark[1]))
    if (url.pathname.endsWith('/marks')) return route.fulfill({ json: { data: server.marks.map(mark) } })
    if (url.pathname === '/api/user/reading-marks') {
      const words = (url.searchParams.get('q') ?? '').toLowerCase()
      const listed = server.marks.filter(({ note, text }) => `${note} ${text}`.toLowerCase().includes(words))
      const data = listed.map(stored => ({ ...mark(stored), issue: summary() }))

      return route.fulfill({ json: { data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length } } })
    }
    if (url.pathname.endsWith('/text')) {
      return route.fulfill({ json: { data: { page: 1, text: `Words of ${url.pathname.split('/').at(-2)}` } } })
    }
    if (url.pathname.endsWith('/position')) {
      const report = request.postDataJSON() as PositionReport
      server.reports.push(report)
      const finished = report.page >= pageCount
      readPage = finished ? null : report.page

      return route.fulfill({
        json: { data: { page: readPage, readAt: finished ? report.observedAt : null, updatedAt: report.observedAt } },
      })
    }

    if (url.pathname === '/api/libraries') {
      return route.fulfill({
        json: { data: [{ publicId: 'sampleLibrary00000001', name: 'Newsstand', slug: 'newsstand', type: 'publication', sortOrder: 1 }] },
      })
    }
    if (url.pathname === '/api/reading/search') {
      return route.fulfill({ json: { data: { total: found.length, issues: [{ issue: summary(), pages: found }] } } })
    }
    if (url.pathname.endsWith('/search')) {
      return route.fulfill({ json: { data: { total: found.length, pages: found } } })
    }

    const opened = url.pathname.split('/').at(-1)
    const isNext = opened === NEXT_ISSUE_ID

    return route.fulfill({
      json: {
        data: {
          ...summary(),
          ...(isNext ? neighbour(NEXT_ISSUE_ID, 1) : {}),
          pageSizes: sizes,
          hasText,
          fileType: comic ? 'cbz' : 'pdf',
          canDownload: true,
          previous: isNext ? neighbour(ISSUE_ID, 0) : neighbour('sampleIssue0000000000', -1),
          next: isNext ? null : neighbour(NEXT_ISSUE_ID, 1),
        },
      },
    })
  }
  await target.route(url => url.pathname.startsWith('/api/'), route => (
    // A page that left takes its unanswered requests with it.
    answer(route).catch(() => undefined)
  ))

  return server
}
