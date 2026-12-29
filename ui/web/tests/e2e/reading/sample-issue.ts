import type { Page, Route } from '@playwright/test'

export const ISSUE_ID = 'sampleIssue0000000001'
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
}

export interface SampleIssue {
  pageCount?: number
  widePages?: number[]
  state?: string
  readPage?: number | null
  hasText?: boolean
}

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
export async function serveSampleIssue(page: Page, issue: SampleIssue = {}): Promise<SampleServer> {
  const { pageCount = 12, widePages = [], state = 'readable', hasText = true } = issue
  const sizes = Array.from({ length: pageCount }, (_, index) => widePages.includes(index + 1) ? WIDE : A4)
  const server: SampleServer = { reports: [], pictures: [], failing: new Set(), delay: 0 }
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
  const found = FOUND_PAGES.map(number => ({ page: number, line: FOUND_LINE }))

  const answer = async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const picture = /\/pages\/(\d+)$/.exec(url.pathname)
    if (picture) {
      const number = Number(picture[1])
      server.pictures.push({ page: number, width: Number(url.searchParams.get('width')) })
      if (server.delay > 0) await new Promise(resolve => { setTimeout(resolve, server.delay) })
      if (server.failing.has(number)) return route.fulfill({ status: 500, json: {} })

      return route.fulfill({ contentType: 'image/svg+xml', body: samplePage(number, sizes[number - 1]) })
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

    return route.fulfill({ json: { data: { ...summary(), pageSizes: sizes, hasText, canDownload: true } } })
  }
  await page.route(url => url.pathname.startsWith('/api/'), route => (
    // A page that left takes its unanswered requests with it.
    answer(route).catch(() => undefined)
  ))

  return server
}
