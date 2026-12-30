import type { BrowserContext, Page, Route } from '@playwright/test'

export const ISSUE_ID = 'sampleIssue0000000001'
export const NEXT_ISSUE_ID = 'sampleIssue0000000002'
export const ISSUE_PATH = `/reading/issues/${ISSUE_ID}`

const A4: [number, number] = [595, 842]
const WIDE: [number, number] = [1190, 842]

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
  /** Refuses every change of a bookmark. */
  refusing: boolean
}

export interface SampleMark {
  page: number
  note: string | null
}

export interface SampleIssue {
  pageCount?: number
  widePages?: number[]
  state?: string
  readPage?: number | null
  hasText?: boolean
  marks?: SampleMark[]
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

/** A page of the invented Sample Weekly, whose number and columns tell where a view stands. */
export function samplePage(page: number, [width, height]: [number, number]): string {
  const hue = (page * 47) % 360
  const lines = Array.from({ length: 40 }, (_, line) => (
    `<text x="40" y="${330 + line * 12}" font-size="9">Page ${page}, line ${line + 1}: the harbour library opens its reading room again after a winter of repairs.</text>`
  ))

  return `<svg xmlns="http://www.w3.org/2000/svg" width="${width * 3}" height="${height * 3}" viewBox="0 0 ${width} ${height}" font-family="serif">
    <rect width="${width}" height="${height}" fill="#fff"/>
    <rect x="40" y="40" width="${width - 80}" height="200" fill="hsl(${hue} 45% 72%)"/>
    <text x="60" y="110" font-size="48" font-weight="700">${page === 1 ? 'Sample Weekly' : `Page ${page}`}</text>
    <text x="40" y="290" font-size="24" font-weight="700">The harbour reads again</text>
    ${lines.join('')}
  </svg>`
}

/** Answers the reading routes for one invented issue. Nothing leaves the browser. */
export async function serveSampleIssue(target: Page | BrowserContext, issue: SampleIssue = {}): Promise<SampleServer> {
  const { pageCount = 12, widePages = [], state = 'readable', hasText = true } = issue
  const sizes = Array.from({ length: pageCount }, (_, index) => widePages.includes(index + 1) ? WIDE : A4)
  const server: SampleServer = {
    reports: [],
    pictures: [],
    failing: new Set(),
    delay: 0,
    marks: issue.marks ?? [],
    smallAtOnce: 0,
    refusing: false,
  }
  let smallOnTheirWay = 0
  let readPage = issue.readPage ?? null
  const summary = () => ({
    publicId: ISSUE_ID,
    publication: { publicId: 'samplePublication0001', title: 'Sample Weekly' },
    designation: { date: '2026-12-17', week: 51, number: null, year: 2026 },
    pageCount,
    coverUrl: null,
    state,
    reading: { page: readPage, readAt: null, updatedAt: null },
    libraryPublicId: 'sampleLibrary00000001',
  })
  const neighbour = (publicId: string, week: number) => ({
    publicId,
    designation: { date: null, week, number: null, year: 2026 },
  })
  const mark = ({ page, note }: SampleMark) => ({
    publicId: `sampleMark${String(page).padStart(11, '0')}`,
    kind: 'bookmark',
    page,
    note,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
  })
  const changeMark = (route: Route, page: number) => {
    if (server.refusing) return route.fulfill({ status: 500, json: { error: { code: 500, message: 'Internal error' } } })
    const stored = server.marks.find(other => other.page === page)
    server.marks = server.marks.filter(other => other !== stored)
    if (route.request().method() === 'DELETE') return route.fulfill({ status: 204 })
    const { note } = route.request().postDataJSON() as { note?: string }
    const changed = { page, note: note === undefined ? stored?.note ?? null : note || null }
    server.marks = [...server.marks, changed].sort((one, other) => one.page - other.page)

    return route.fulfill({ json: { data: mark(changed) } })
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

      return route.fulfill({ contentType: 'image/svg+xml', body: samplePage(number, sizes[number - 1]) })
    }
    const bookmark = /\/bookmarks\/(\d+)$/.exec(url.pathname)
    if (bookmark) return changeMark(route, Number(bookmark[1]))
    if (url.pathname.endsWith('/marks')) return route.fulfill({ json: { data: server.marks.map(mark) } })
    if (url.pathname === '/api/user/reading-marks') {
      const words = (url.searchParams.get('q') ?? '').toLowerCase()
      const listed = server.marks.filter(({ note }) => words === '' || note?.toLowerCase().includes(words))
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
          ...(isNext ? neighbour(NEXT_ISSUE_ID, 52) : {}),
          pageSizes: sizes,
          hasText,
          canDownload: true,
          previous: isNext ? neighbour(ISSUE_ID, 51) : neighbour('sampleIssue0000000000', 50),
          next: isNext ? null : neighbour(NEXT_ISSUE_ID, 52),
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
