import { cleanup, fireEvent, screen } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, type AxiosRequestConfig, type InternalAxiosRequestConfig } from 'axios'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { Toaster } from 'sonner'
import { afterEach, beforeEach, vi } from 'vitest'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { render } from '../../../../tests/test-utils'
import type { IssueDetail, PageMark } from '../api/types'
import { IssueReaderPage } from '../pages/IssueReaderPage'
import { useReaderViewStore } from '../stores/reader-view-store'
import { Address, KeyboardShortcuts } from './ReaderSurroundings'

export const ISSUE_PATH = '/api/reading/issues/issue-1'
export const PAGE_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)$/
export const TEXT_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)\/text$/
const MARKS_PATH = `${ISSUE_PATH}/marks`
const BOOKMARK_PATH = /^\/api\/reading\/issues\/issue-1\/bookmarks\/(\d+)$/

export const ISSUE: IssueDetail = {
  publicId: 'issue-1',
  publication: { publicId: 'publication-1', title: 'Sample Weekly' },
  designation: { date: '2026-12-17', week: 51, number: null, year: 2026 },
  pageCount: 12,
  coverUrl: null,
  state: 'readable',
  reading: { page: null, readAt: null, updatedAt: null },
  libraryPublicId: 'library-1',
  pageSizes: Array.from({ length: 12 }, (): [number, number] => [600, 800]),
  hasText: true,
  canDownload: true,
  previous: null,
  next: null,
}

export function aMark(page: number, note: string | null = null): PageMark {
  return {
    publicId: `mark-${page}`,
    kind: 'bookmark',
    page,
    note,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
  }
}

export const press = (key: string) => fireEvent.keyDown(document.activeElement ?? document.body, { key })
export const announced = () => screen.getByText(/^Pages? \d+(?: and \d+)? of \d+/)
export const isCovered = (query: string) => ({
  matches: query === '(max-width: 767px)',
  addEventListener: vi.fn(),
  removeEventListener: vi.fn(),
})

/** A server with one issue, its pages and the member's bookmarks, and the page that reads it. Call it once in a test file. */
export function readerHarness() {
  const harness = {
    api: null as unknown as MockAdapter,
    client: null as unknown as OwnedQueryClient,
    stage: { width: 1400, height: 800 },
    /** How often the picture of a page still fails. */
    failures: new Map<number, number>(),
    /** What the server stores. */
    marks: [] as PageMark[],
    /** The answer to every change of a bookmark while it is set. */
    refusal: null as { status: number; message: string } | null,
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
    api.onGet(PAGE_PATH).reply(({ url }) => {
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
      const mark = aMark(page, note === undefined ? stored?.note ?? null : note || null)
      harness.marks = [...harness.marks.filter(other => other !== stored), mark].sort((one, other) => one.page - other.page)

      return [200, { data: mark }]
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

  afterEach(() => {
    cleanup()
    harness.api.restore()
    harness.client.dispose()
    usePlayerStore.setState(usePlayerStore.getInitialState())
    useReaderViewStore.setState(useReaderViewStore.getInitialState())
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  return harness
}
