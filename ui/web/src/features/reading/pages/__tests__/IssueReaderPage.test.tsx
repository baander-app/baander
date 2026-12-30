import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClientProvider } from '@tanstack/react-query'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { render } from '../../../../../tests/test-utils'
import type { IssueDetail } from '../../api/types'
import { IssueReaderPage } from '../IssueReaderPage'

const ISSUE_PATH = '/api/reading/issues/issue-1'
const PAGE_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)$/
const SEARCH_PATH = `${ISSUE_PATH}/search`
const TEXT_PATH = /^\/api\/reading\/issues\/issue-1\/pages\/(\d+)\/text$/

const ISSUE: IssueDetail = {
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
}

let api: MockAdapter
let client: OwnedQueryClient
let stage = { width: 1400, height: 800 }
/** How often the picture of a page still fails. */
let failures: Map<number, number>
/** What the global Space shortcut calls. */
const setIsPlaying = vi.fn()

function KeyboardShortcuts() {
  useKeyboardShortcuts()

  return null
}

function answerIssue(changes: Partial<IssueDetail> = {}) {
  api.onGet(ISSUE_PATH).reply(200, { data: { ...ISSUE, ...changes } })
}

function Address() {
  const { search } = useLocation()

  return <output aria-label="Address">{search}</output>
}

async function openIssue(changes: Partial<IssueDetail> = {}, search = '') {
  answerIssue(changes)
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/reading', `/reading/issues/issue-1${search}`]}>
        <KeyboardShortcuts />
        <Address />
        <Routes>
          <Route path="/reading" element={<p>Reading home</p>} />
          <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
  await screen.findByRole('region', { name: /Sample Weekly/ })
}

const press = (key: string) => fireEvent.keyDown(document.activeElement ?? document.body, { key })
const announced = () => screen.getByText(/^Pages? \d+(?: and \d+)? of \d+$/)
const reports = () => api.history.put.map(({ data }) => (JSON.parse(data as string) as { page: number }).page)
const askedPages = () => api.history.get.flatMap(({ url }) => PAGE_PATH.exec(url ?? '')?.[1] ?? []).map(Number)

beforeEach(() => {
  stage = { width: 1400, height: 800 }
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockImplementation(() => stage.width)
  vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockImplementation(() => stage.height)
  let made = 0
  vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:page-${++made}`)
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined)
  client = new OwnedQueryClient()
  client.setDefaultOptions({ queries: { retry: false } })
  api = new MockAdapter(AXIOS_INSTANCE)
  api.onGet(TEXT_PATH).reply(({ url }) => [200, { data: { page: 1, text: `Words of page ${TEXT_PATH.exec(url!)![1]}` } }])
  failures = new Map()
  api.onGet(PAGE_PATH).reply(({ url }) => {
    const page = Number(PAGE_PATH.exec(url!)![1])
    const left = failures.get(page) ?? 0
    failures.set(page, left - 1)

    return left > 0 ? [500] : [200, new Blob(['jpeg'], { type: 'image/jpeg' })]
  })
  api.onPut(`${ISSUE_PATH}/position`).reply(({ data }) => (
    [200, { data: { page: (JSON.parse(data as string) as { page: number }).page, readAt: null, updatedAt: null } }]
  ))
  setIsPlaying.mockReset()
  usePlayerStore.setState({ isPlaying: true, setIsPlaying })
})

afterEach(() => {
  cleanup()
  api.restore()
  client.dispose()
  usePlayerStore.setState(usePlayerStore.getInitialState())
  vi.restoreAllMocks()
})

describe('reading an issue', () => {
  it('shows the cover alone and then two pages side by side in a wide window', async () => {
    await openIssue()
    expect(announced()).toHaveTextContent('Page 1 of 12')
    expect(await screen.findByRole('img', { name: 'Page 1' })).toBeVisible()

    press('ArrowRight')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    expect(await screen.findByRole('img', { name: 'Page 3' })).toBeVisible()
  })

  it('pairs pages 1 and 2 with the shift control, which a narrow window does not have', async () => {
    await openIssue()
    await userEvent.click(screen.getByRole('button', { name: 'Shift pairs' }))
    expect(announced()).toHaveTextContent('Pages 1 and 2 of 12')
    expect(screen.getByRole('button', { name: 'Shift pairs' })).toHaveAttribute('aria-pressed', 'true')
  })

  it('shows one page below 900 px', async () => {
    stage = { width: 899, height: 800 }
    await openIssue()
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Page 2 of 12')
    expect(screen.queryByRole('button', { name: 'Shift pairs' })).not.toBeInTheDocument()
  })

  it('opens at the page another device reported, even when an older answer is cached', async () => {
    client.setQueryData([ISSUE_PATH], { data: ISSUE })
    await openIssue({ reading: { page: 7, readAt: null, updatedAt: '2026-12-29T10:00:00Z' } })
    expect(announced()).toHaveTextContent('Pages 6 and 7 of 12')
  })

  it('gives the words of the shown pages to a screen reader', async () => {
    await openIssue()
    expect(await screen.findByText('Words of page 1')).toBeInTheDocument()
    press('ArrowRight')
    expect(await screen.findByText('Words of page 2')).toBeInTheDocument()
    expect(await screen.findByText('Words of page 3')).toBeInTheDocument()
    expect(screen.queryByText('Words of page 1')).not.toBeInTheDocument()
  })

  it('asks for no words of an issue that has none', async () => {
    await openIssue({ hasText: false })
    await screen.findByRole('img', { name: 'Page 1' })
    expect(api.history.get.filter(({ url }) => TEXT_PATH.test(url ?? ''))).toEqual([])
  })

  it('offers a page that failed again in its place, while the reader goes on turning', async () => {
    failures.set(2, 2)
    stage = { width: 800, height: 800 }
    await openIssue()
    await waitFor(() => expect(askedPages()).toContain(5))
    press('ArrowRight')
    expect(await screen.findByRole('button', { name: 'Retry page 2' })).toBeEnabled()
    press('ArrowRight')
    expect(await screen.findByRole('img', { name: 'Page 3' })).toBeVisible()
  })

  it('loads a failed page with Retry', async () => {
    failures.set(1, 1)
    await openIssue()
    await userEvent.click(await screen.findByRole('button', { name: 'Retry page 1' }))
    expect(await screen.findByRole('img', { name: 'Page 1' })).toBeVisible()
  })

  it('asks for the large picture when the page is wider than the usual one', async () => {
    vi.stubGlobal('devicePixelRatio', 3)
    await openIssue()
    await waitFor(() => expect(api.history.get.some(({ params }) => params?.width === 2400)).toBe(true))
    vi.unstubAllGlobals()
  })
})

describe('what plays beside the reading', () => {
  it('is paused from the reader, whose keys go on turning', async () => {
    usePlayerStore.setState({ currentTrack: { publicId: 'song', title: 'Low Tide', available: true } })
    await openIssue()
    await userEvent.click(screen.getByRole('button', { name: 'Pause Low Tide' }))
    expect(setIsPlaying).toHaveBeenCalledExactlyOnceWith(false)

    act(() => usePlayerStore.setState({ isPlaying: false }))
    expect(screen.getByRole('button', { name: 'Play Low Tide' })).toBeVisible()
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
  })

  it('has no button while there is nothing', async () => {
    await openIssue()
    expect(screen.queryByRole('button', { name: /^(?:Pause|Play|Stop)/ })).toBeNull()
  })
})

describe('the search in the open issue', () => {
  const panel = () => within(screen.getByRole('complementary', { name: 'Search this issue' }))

  async function search(words: string) {
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    expect(panel().getByRole('textbox', { name: 'Words on the pages' })).toHaveFocus()
    await userEvent.keyboard(`${words}{Enter}`)
  }

  beforeEach(() => {
    api.onGet(SEARCH_PATH).reply(200, {
      data: {
        total: 2,
        pages: [4, 9].map(page => ({ page, line: [{ text: 'the ', match: false }, { text: 'harbour', match: true }] })),
      },
    })
  })

  it('lists the pages beside the issue, and a page of the list opens there', async () => {
    await openIssue()
    await search('harbour')

    expect(await panel().findByText('2 pages')).toBeInTheDocument()
    expect(api.history.get.find(({ url }) => url === SEARCH_PATH)?.params).toEqual({ q: 'harbour' })
    await userEvent.click(panel().getByRole('button', { name: /^Page 9/ }))
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12')
    expect(panel().getByRole('button', { name: /^Page 9/ })).toHaveAttribute('aria-current', 'page')
    expect(panel().getByRole('button', { name: /^Page 4/ })).not.toHaveAttribute('aria-current')
  })

  it('keeps the keys of the reader from the words, and closes on Escape without leaving the issue', async () => {
    await openIssue()
    await search('f f')
    expect(announced()).toHaveTextContent('Page 1 of 12')

    press('Escape')
    expect(screen.queryByRole('complementary')).toBeNull()
    expect(screen.getByRole('region', { name: /Sample Weekly/ })).toHaveFocus()
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')

    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    expect(panel().getByRole('textbox')).toHaveValue('f f')
    act(() => screen.getByRole('region', { name: /Sample Weekly/ }).focus())
    press('Escape')
    expect(screen.queryByRole('complementary')).toBeNull()
    expect(screen.queryByText('Reading home')).toBeNull()
  })

  it('gives way to the chosen page where it covers the pages', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query === '(max-width: 767px)', addEventListener: vi.fn(), removeEventListener: vi.fn() }))
    await openIssue()
    await search('harbour')
    await userEvent.click(await panel().findByRole('button', { name: /^Page 4/ }))

    expect(screen.queryByRole('complementary')).toBeNull()
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    vi.unstubAllGlobals()
  })

  it('says when the issue has no text', async () => {
    await openIssue({ hasText: false })
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))

    expect(panel().getByText('This issue has no searchable text.')).toBeInTheDocument()
    expect(panel().queryByRole('textbox')).toBeNull()
    expect(screen.getByRole('complementary')).toHaveFocus()
  })

  it('says when no page has the words, and offers to search again after a failure', async () => {
    let answers = 0
    api.onGet(SEARCH_PATH).reply(() => ++answers === 1 ? [500] : [200, { data: { total: 0, pages: [] } }])
    await openIssue()
    await search('ferry')

    await userEvent.click(await panel().findByRole('button', { name: 'Retry' }))
    expect(await panel().findByText('No page has these words.')).toBeInTheDocument()
  })
})

describe('the place in an issue', () => {
  beforeEach(() => { vi.useFakeTimers({ shouldAdvanceTime: true }) })
  afterEach(() => { vi.useRealTimers() })

  it('opens at the page that a search result asks for, and moves there only when the member reads on', async () => {
    await openIssue({ reading: { page: 3, readAt: null, updatedAt: null } }, '?page=8')
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12')
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(reports()).toEqual([])
    expect(screen.getByLabelText('Address')).toHaveTextContent('?page=8')

    press('ArrowRight')
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reports()).toEqual([10])
    // A reload would otherwise open the issue at the result again.
    expect(screen.getByLabelText('Address')).toBeEmptyDOMElement()
  })

  it('does not mark an issue as read because a search result is on its last page', async () => {
    await openIssue({}, '?page=12')
    expect(announced()).toHaveTextContent('Page 12 of 12')
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(reports()).toEqual([])
  })

  it('reports one page for many quick turns, and none for an issue that is only opened', async () => {
    await openIssue()
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(reports()).toEqual([])
    for (let turn = 0; turn < 4; turn++) press('ArrowRight')
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reports()).toEqual([8])
  })

  it('stays on the last page and reports it, which marks the issue as read', async () => {
    await openIssue({ reading: { page: 10, readAt: null, updatedAt: null } })
    for (let turn = 0; turn < 3; turn++) press('ArrowRight')
    expect(announced()).toHaveTextContent('Page 12 of 12')
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reports()).toEqual([12])
  })

  it('reports the last page as soon as it is one of two that are shown', async () => {
    await openIssue({ pageCount: 5, pageSizes: ISSUE.pageSizes.slice(0, 5) })
    press('End')
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 5')
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reports()).toEqual([5])
  })

  it('reports the only page of an issue, which nobody can turn to', async () => {
    await openIssue({ pageCount: 1, pageSizes: [[600, 800]] })
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reports()).toEqual([1])
  })

  it('reports at once when the member goes back', async () => {
    await openIssue()
    press('ArrowRight')
    press('Escape')
    expect(screen.getByText('Reading home')).toBeInTheDocument()
    await act(() => vi.advanceTimersByTimeAsync(10))
    expect(reports()).toEqual([2])
  })
})

describe('keys and controls', () => {
  it('turns with Space while the music goes on', async () => {
    await openIssue()
    press(' ')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    expect(setIsPlaying).not.toHaveBeenCalled()
  })

  it('turns after a press outside the reader took the focus away', async () => {
    await openIssue()
    act(() => (document.activeElement as HTMLElement).blur())
    press(' ')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    expect(setIsPlaying).not.toHaveBeenCalled()
  })

  it('turns with the buttons at the edges, which end with the issue, and leaves Space to the pages', async () => {
    await openIssue({ pageCount: 3, pageSizes: ISSUE.pageSizes.slice(0, 3) })
    expect(screen.getByRole('button', { name: 'Previous page' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Fit width' }))
    expect(screen.getByRole('button', { name: 'Fit width' })).not.toHaveFocus()
    await userEvent.click(screen.getByRole('button', { name: 'Next page' }))
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 3')
    expect(screen.getByRole('button', { name: 'Next page' })).toBeDisabled()
  })

  it('gives Space back to the music once it is closed', async () => {
    await openIssue()
    press('Escape')
    press(' ')
    expect(setIsPlaying).toHaveBeenCalledExactlyOnceWith(false)
  })

  it('leaves keys with a modifier to the global shortcuts', async () => {
    const playNext = vi.fn()
    usePlayerStore.setState({ playNext })
    await openIssue()
    fireEvent.keyDown(document.body, { key: 'ArrowRight', ctrlKey: true })
    expect(playNext).toHaveBeenCalledOnce()
    expect(announced()).toHaveTextContent('Page 1 of 12')
  })

  it('takes a page number, and leaves the keys to the field while one is typed', async () => {
    await openIssue()
    const field = screen.getByRole('textbox', { name: 'Page number' })
    await userEvent.click(field)
    await userEvent.keyboard('9{Enter}')
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12')
    expect(field).not.toHaveFocus()

    await userEvent.click(field)
    await userEvent.keyboard('3{Escape}')
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12')
  })

  it('moves the slider by pages and tells its value in words', async () => {
    await openIssue()
    const slider = screen.getByRole('slider', { name: 'Page' })
    expect(slider).toHaveAttribute('aria-valuetext', 'Page 1 of 12')
    act(() => slider.focus())
    fireEvent.keyDown(slider, { key: 'ArrowRight' })
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    expect(slider).toHaveAttribute('aria-valuetext', 'Pages 2 and 3 of 12')
  })

  it('covers the window with F, and leaves it with Escape before it leaves the issue', async () => {
    await openIssue()
    press('f')
    const button = screen.getByRole('button', { name: 'Leave full screen' })
    press('Escape')
    expect(button).toHaveAccessibleName('Full screen')
    expect(screen.queryByText('Reading home')).not.toBeInTheDocument()
    press('Escape')
    expect(screen.getByText('Reading home')).toBeInTheDocument()
  })

  it('hides the controls after three seconds, and brings them back for a pointer and for the focus', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    try {
      await openIssue()
      const reader = screen.getByRole('region', { name: /Sample Weekly/ })
      expect(reader).not.toHaveAttribute('data-rested')
      act(() => { vi.advanceTimersByTime(3000) })
      expect(reader).toHaveAttribute('data-rested')

      fireEvent.pointerMove(reader, { pointerType: 'mouse' })
      expect(reader).not.toHaveAttribute('data-rested')
      act(() => { vi.advanceTimersByTime(3000) })
      expect(reader).toHaveAttribute('data-rested')

      act(() => screen.getByRole('button', { name: 'Back' }).focus())
      act(() => { vi.advanceTimersByTime(10_000) })
      expect(reader).not.toHaveAttribute('data-rested')
    } finally {
      vi.useRealTimers()
    }
  })

  it('offers the original file only to a member who may save it', async () => {
    await openIssue({ canDownload: false })
    expect(screen.queryByRole('button', { name: 'Download the PDF' })).not.toBeInTheDocument()
  })
})

describe('an issue that cannot be opened', () => {
  async function openUnreadable(changes: Partial<IssueDetail>) {
    answerIssue(changes)
    render(
      <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={['/reading/issues/issue-1']}>
          <Routes>
            <Route path="/reading/publications/:publicationId" element={<p>Issues of the title</p>} />
            <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
          </Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )
    return screen.findByRole('alert')
  }

  it.each([
    ['damaged', 'Damaged file'],
    ['encrypted', 'Protected by a password'],
    ['unsupported', 'Not readable on this server'],
  ] as const)('says that it is %s and offers the file, without Retry', async (state, reason) => {
    expect(await openUnreadable({ state, pageCount: null, pageSizes: [] })).toHaveTextContent(reason)
    expect(screen.queryByRole('button', { name: 'Retry' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Download the PDF' })).toBeEnabled()
    expect(askedPages()).toEqual([])
  })

  it('looks for a file that is not available again', async () => {
    const notice = await openUnreadable({ state: 'unavailable', canDownload: false })
    expect(notice).toHaveTextContent('File not available')
    expect(screen.queryByRole('button', { name: 'Download the PDF' })).not.toBeInTheDocument()

    api.onGet(ISSUE_PATH).reply(200, { data: ISSUE })
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('region', { name: /Sample Weekly/ })).toBeInTheDocument()
  })

  it('leads to the issues of the title when nothing of the application lies behind it', async () => {
    await openUnreadable({ state: 'damaged' })
    await userEvent.click(screen.getByRole('button', { name: 'Back' }))
    expect(screen.getByText('Issues of the title')).toBeInTheDocument()
  })

  it('shows the reason in the page when the file goes away while it is read', async () => {
    api.onGet(PAGE_PATH).reply(409, new Blob(
      [JSON.stringify({ error: { message: 'Gone', code: 409, details: { reason: 'unavailable' } } })],
      { type: 'application/json' },
    ))
    await openIssue()
    const retry = await screen.findByRole('button', { name: 'Retry page 1' })
    expect(retry.closest('[role="alert"]')).toHaveTextContent('File not available')
  })
})

it('shows the stored cover until the first page is drawn', async () => {
  api.onGet(PAGE_PATH).reply(() => new Promise(() => undefined))
  api.onGet('/api/images/cover/file').reply(200, new Blob(['cover']))

  await openIssue({ coverUrl: '/api/images/cover/file' })

  const firstPage = document.querySelector('[data-page="1"]')
  await waitFor(() => expect(firstPage?.querySelector('img')).toHaveAttribute('alt', ''))
  expect(document.querySelector('[data-page="2"] img')).toBeNull()
})

describe('the context panel', () => {
  it('gives its room to the reader and comes back afterwards', async () => {
    useContextPanelStore.setState({ isOpen: true })

    await openIssue()
    expect(useContextPanelStore.getState().isOpen).toBe(false)
    await userEvent.click(screen.getByRole('button', { name: 'Back' }))

    expect(await screen.findByText('Reading home')).toBeInTheDocument()
    expect(useContextPanelStore.getState().isOpen).toBe(true)
  })

  it('stays closed when it was closed before', async () => {
    useContextPanelStore.setState({ isOpen: false })

    await openIssue()
    await userEvent.click(screen.getByRole('button', { name: 'Back' }))

    expect(await screen.findByText('Reading home')).toBeInTheDocument()
    expect(useContextPanelStore.getState().isOpen).toBe(false)
  })

  it('stays closed when the next track selects itself while the issue is read', async () => {
    useContextPanelStore.setState({ isOpen: true })
    await openIssue()

    act(() => useContextPanelStore.getState().setSelectedItem({ type: 'song', publicId: 'song-2' }, { focus: false }))

    expect(useContextPanelStore.getState()).toMatchObject({ isOpen: false, selectedItem: { publicId: 'song-2' } })
    act(() => useContextPanelStore.getState().setOpen(true))
    expect(useContextPanelStore.getState().isOpen).toBe(true)
  })

  it('keeps its own Escape and arrows', async () => {
    await openIssue()
    const aside = document.body.appendChild(document.createElement('aside'))
    const button = aside.appendChild(document.createElement('button'))

    fireEvent.keyDown(button, { key: 'Escape' })
    fireEvent.keyDown(button, { key: 'ArrowRight' })

    expect(screen.queryByText('Reading home')).not.toBeInTheDocument()
    expect(announced()).toHaveTextContent(/^Page 1 of/)
    aside.remove()
  })
})
