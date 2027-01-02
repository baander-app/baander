import { cleanup, fireEvent, screen } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, type AxiosRequestConfig, type InternalAxiosRequestConfig } from 'axios'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { Toaster } from 'sonner'
import { afterEach, beforeEach, vi } from 'vitest'
import { useBookLookStore } from '@/features/books/stores/book-look-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { noticesGone } from '../../../../tests/notices'
import { render } from '../../../../tests/test-utils'
import type { IssueDetail, PageMark } from '../api/types'
import type { PageWord } from '../components/reader/word-selection'
import { IssueReaderPage } from '../pages/IssueReaderPage'
import { useReaderViewStore } from '../stores/reader-view-store'
import { aBookmark, aHighlight, known } from './fixtures'
import { Address, KeyboardShortcuts } from './ReaderSurroundings'

export const ISSUE_PATH = '/api/reading/issues/issue-1'
export const PAGE_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)$/
export const TEXT_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)\/text$/
const MARKS_PATH = `${ISSUE_PATH}/marks`
export const WORDS_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)\/words(?:\?q=(.*))?$/
const HIGHLIGHTS_PATH = `${ISSUE_PATH}/highlights`
const MARK_PATH = /^\/api\/reading\/marks\/(.+)$/
const BOOKMARK_PATH = /^\/api\/reading\/issues\/issue-1\/bookmarks\/(\d+)$/

export const ISSUE: IssueDetail = {
  publicId: 'issue-1',
  publication: { publicId: 'publication-1', title: 'Sample Weekly', rightToLeft: false, language: null },
  kind: 'magazine',
  designation: known({ date: '2026-12-17', week: 51, year: 2026 }),
  pageCount: 12,
  coverUrl: null,
  state: 'readable',
  reading: { page: null, readAt: null, updatedAt: null },
  libraryPublicId: 'library-1',
  pageSizes: Array.from({ length: 12 }, (): [number, number] => [600, 800]),
  hasText: true,
  fileType: 'pdf',
  canDownload: true,
  previous: null,
  next: null,
}

/** What makes the issue one of a title that is read from right to left. */
export const RIGHT_TO_LEFT: Partial<IssueDetail> = {
  publication: { ...ISSUE.publication, rightToLeft: true },
}

/** What makes the issue a comic. */
export const COMIC: Partial<IssueDetail> = {
  kind: 'comic',
  designation: known({ number: 12, year: 2019, name: 'The Long Night' }),
  hasText: false,
  fileType: 'cbz',
}

/**
 * Two lines of three words on every page, 100 px wide and 40 px high on a page of 600 by 800 px. The
 * last word of the first line is divided.
 */
export const SAMPLE_WORDS: PageWord[] = [
  ['The', 'harbour', 'libra'],
  ['ry', 'opens', 'again'],
].flatMap((line, row) => line.map((text, column): PageWord => ({
  text,
  box: [1000 + column * 2000, 5000 + row * 1000, 2667 + column * 2000, 5500 + row * 1000],
  line: row,
  block: 0,
  continues: text === 'libra',
  match: null,
})))

export const press = (key: string) => fireEvent.keyDown(document.activeElement ?? document.body, { key })
export const announced = () => screen.getByText(/^Pages? \d+(?: and \d+)? of \d+/)
/** The size of a reader whose panel covers the pages. */
export const NARROW = { width: 390, height: 800 }

/** A server with one issue, its pages and the member's bookmarks, and the page that reads it. Call it once in a test file. */
export function readerHarness() {
  const harness = {
    api: null as unknown as MockAdapter,
    client: null as unknown as OwnedQueryClient,
    stage: { width: 1400, height: 800 },
    /** How often the picture of a page still fails, not counting the small one. */
    failures: new Map<number, number>(),
    /** What the server stores. */
    marks: [] as PageMark[],
    /** The answer to every change of a bookmark while it is set. */
    refusal: null as { status: number; message: string } | null,
    /** The words of a page that has others than the sample. */
    words: new Map<number, PageWord[]>(),
    /** What an answer to a change of a bookmark waits for. */
    gate: Promise.resolve(),
    /** How often the list of bookmarks still fails. */
    unreadable: 0,
    /** What the global Space shortcut calls. */
    setIsPlaying: vi.fn(),

    reports: () => harness.api.history.put
      .filter(({ url }) => url === `${ISSUE_PATH}/position`)
      .map(({ data }) => (JSON.parse(data as string) as { page: number }).page),
    askedPages: () => harness.api.history.get
      .filter(({ params }) => (params as { width?: number } | undefined)?.width !== 240)
      .flatMap(({ url }) => PAGE_PATH.exec(url ?? '')?.[1] ?? [])
      .map(Number),

    async openIssue(changes: Partial<IssueDetail> = {}, search = '') {
      harness.api.onGet(ISSUE_PATH).reply(200, { data: { ...ISSUE, ...changes } })
      render(
        <QueryClientProvider client={harness.client}>
          <MemoryRouter initialEntries={['/reading', `/reading/issues/issue-1${search}`]}>
            <KeyboardShortcuts />
            <Address />
            <Routes>
              <Route path="/reading" element={<p>Reading home</p>} />
              <Route path="/reading/publications/:publicationId" element={<p>Issues of the title</p>} />
              <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
            </Routes>
          </MemoryRouter>
          <Toaster />
        </QueryClientProvider>,
      )
      await screen.findByRole('region', { name: /Sample Weekly/ })
    },
  }

  function refuse(config: AxiosRequestConfig) {
    if (!harness.refusal) return
    const { status, message } = harness.refusal
    const request = config as InternalAxiosRequestConfig
    throw new AxiosError(message, AxiosError.ERR_BAD_REQUEST, request, null, {
      status,
      statusText: '',
      headers: {},
      config: request,
      data: { error: { code: status, message } },
    })
  }

  beforeEach(() => {
    harness.stage = { width: 1400, height: 800 }
    harness.failures = new Map()
    harness.marks = []
    harness.refusal = null
    harness.words = new Map()
    harness.gate = Promise.resolve()
    harness.unreadable = 0
    for (const [property, side] of [['clientWidth', 'width'], ['offsetWidth', 'width'], ['clientHeight', 'height'], ['offsetHeight', 'height']] as const) {
      vi.spyOn(HTMLElement.prototype, property, 'get').mockImplementation(() => harness.stage[side])
    }
    // jsdom has no pointer capture, which a notice takes when it is pressed.
    HTMLElement.prototype.setPointerCapture = () => undefined
    let made = 0
    vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:page-${++made}`)
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined)
    harness.client = new OwnedQueryClient()
    harness.client.setDefaultOptions({ queries: { retry: false } })
    const api = new MockAdapter(AXIOS_INSTANCE)
    harness.api = api
    api.onGet(TEXT_PATH).reply(({ url }) => [200, { data: { page: 1, text: `Words of page ${TEXT_PATH.exec(url!)![1]}` } }])
    api.onGet(PAGE_PATH).reply(({ url, params }) => {
      if ((params as { width?: number } | undefined)?.width === 240) return [200, new Blob(['jpeg'], { type: 'image/jpeg' })]
      const page = Number(PAGE_PATH.exec(url!)![1])
      const left = harness.failures.get(page) ?? 0
      harness.failures.set(page, left - 1)

      return left > 0 ? [500] : [200, new Blob(['jpeg'], { type: 'image/jpeg' })]
    })
    api.onPut(`${ISSUE_PATH}/position`).reply(({ data }) => (
      [200, { data: { page: (JSON.parse(data as string) as { page: number }).page, readAt: null, updatedAt: null } }]
    ))
    api.onGet(MARKS_PATH).reply(() => harness.unreadable-- > 0 ? [500] : [200, { data: harness.marks }])
    api.onPut(BOOKMARK_PATH).reply(async config => {
      await harness.gate
      refuse(config)
      const { url, data } = config
      const page = Number(BOOKMARK_PATH.exec(url!)![1])
      const { note } = JSON.parse(data as string) as { note?: string }
      const stored = harness.marks.find(mark => mark.page === page)
      const mark = aBookmark(page, note === undefined ? stored?.note ?? null : note || null)
      harness.marks = [...harness.marks.filter(other => other !== stored), mark].sort((one, other) => one.page - other.page)

      return [200, { data: mark }]
    })
    api.onGet(WORDS_PATH).reply(({ url }) => {
      const [, page, query] = WORDS_PATH.exec(url!)!
      const asked = query && decodeURIComponent(query)
      const words = (harness.words.get(Number(page)) ?? SAMPLE_WORDS)
        .map(word => ({ ...word, match: word.text === asked ? 1 : null }))

      return [200, { data: { page: Number(page), matches: words.filter(({ match }) => match !== null).length, words } }]
    })
    api.onPost(HIGHLIGHTS_PATH).reply(async config => {
      await harness.gate
      refuse(config)
      const mark = aHighlight(0, { note: null, ...JSON.parse(config.data as string) as object })
      const stored = { ...mark, publicId: `highlight-${mark.page}-${harness.marks.length}`, note: mark.note || null }
      harness.marks = [...harness.marks, stored]

      return [201, { data: stored }]
    })
    api.onPut(MARK_PATH).reply(async config => {
      await harness.gate
      refuse(config)
      const id = MARK_PATH.exec(config.url!)![1]
      const changes = JSON.parse(config.data as string) as Partial<PageMark>
      harness.marks = harness.marks.map(mark => mark.publicId === id ? { ...mark, ...changes } : mark)

      return [200, { data: harness.marks.find(({ publicId }) => publicId === id) }]
    })
    api.onDelete(MARK_PATH).reply(async config => {
      await harness.gate
      refuse(config)
      harness.marks = harness.marks.filter(({ publicId }) => publicId !== MARK_PATH.exec(config.url!)![1])

      return [204]
    })
    api.onDelete(BOOKMARK_PATH).reply(async config => {
      await harness.gate
      refuse(config)
      const { url } = config
      harness.marks = harness.marks.filter(({ page }) => page !== Number(BOOKMARK_PATH.exec(url!)![1]))

      return [204]
    })
    harness.setIsPlaying.mockReset()
    usePlayerStore.setState({ isPlaying: true, setIsPlaying: harness.setIsPlaying })
  })

  afterEach(async () => {
    await noticesGone()
    cleanup()
    harness.api.restore()
    harness.client.dispose()
    usePlayerStore.setState(usePlayerStore.getInitialState())
    useReaderViewStore.setState(useReaderViewStore.getInitialState())
    useBookLookStore.setState(useBookLookStore.getInitialState())
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  return harness
}
