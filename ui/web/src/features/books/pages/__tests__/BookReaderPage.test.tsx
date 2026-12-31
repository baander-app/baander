import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, type AxiosRequestConfig, type InternalAxiosRequestConfig } from 'axios'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { Toaster } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { OwnedQueryClient } from '@/shared/live/query-client'
import type { BookEvent } from '../../../../../../book-view/src/index.ts'
import { noticesGone } from '../../../../../tests/notices'
import { render } from '../../../../../tests/test-utils'
import { FakeBookView, seen, selected } from '../../__tests__/fake-engine'
import { aBook, aBookmark, aHighlight, begun, detailsOf } from '../../__tests__/fixtures'
import type { BookDetail, BookMark } from '../../api/types'
import { useBookLookStore } from '../../stores/book-look-store'
import { BookReaderPage } from '../BookReaderPage'

vi.mock('../../../../../../book-view/src/index.ts', async original => ({
  ...await original<object>(),
  BookView: (await import('../../__tests__/fake-engine')).FakeBookView,
}))

const PATH = '/api/books/book-1'
const FILES = { url: '/api/books/files/book-1/first/', expiresAt: '2099-01-01T00:00:00Z', revision: 'first' }
const FIRST_PAGE = { section: 2, from: 0, to: 900, share: [0, 0.1] as [number, number] }
const SECOND_PAGE = { section: 2, from: 900, to: 1800, share: [0.1, 0.21] as [number, number] }
const HARBOUR = { section: 3, from: 0, to: 900, share: [0.33, 0.44] as [number, number], chapter: 2 }

let api: MockAdapter
let client: OwnedQueryClient
let marks: BookMark[]

function Address() {
  const { pathname, search } = useLocation()

  return <output aria-label="Address">{pathname + search}</output>
}

const engine = () => FakeBookView.last
const say = (event: BookEvent) => act(() => engine().tell(event))
const press = (key: string, options: KeyboardEventInit = {}) => (
  fireEvent.keyDown(document.activeElement ?? document.body, { key, ...options })
)
const reports = () => api.history.put.filter(({ url }) => url === `${PATH}/position`).map(({ data }) => JSON.parse(data as string) as object)
const button = (name: string | RegExp) => screen.getByRole('button', { name })

/** Refuses a request as the client of the app gives it on, with the reason of the server. */
function conflict(message: string, reason: string) {
  return (config: AxiosRequestConfig): never => {
    const request = config as InternalAxiosRequestConfig
    throw new AxiosError(message, AxiosError.ERR_BAD_REQUEST, request, null, {
      status: 409,
      statusText: '',
      headers: {},
      config: request,
      data: { error: { code: 409, message, details: { reason } } },
    })
  }
}

function mount(address = '/reading/books/book-1/read') {
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/reading/books', address]}>
        <Address />
        <Routes>
          <Route path="/reading/books" element={<p>All books</p>} />
          <Route path="/reading/books/:bookId/read" element={<BookReaderPage />} />
        </Routes>
      </MemoryRouter>
      <Toaster />
    </QueryClientProvider>,
  )
}

/** Opens the book with its first pages in sight. */
async function open(changes: Partial<BookDetail> = {}, search = '') {
  api.onGet(PATH).reply(200, { data: detailsOf(aBook('book-1'), changes) })
  mount(`/reading/books/book-1/read${search}`)
  await screen.findByRole('region', { name: 'Fyrmesteren' })
  say(seen('open', FIRST_PAGE))
}

beforeEach(() => {
  for (const [property, size] of [['clientWidth', 1400], ['offsetWidth', 1400], ['clientHeight', 900], ['offsetHeight', 900]] as const) {
    vi.spyOn(HTMLElement.prototype, property, 'get').mockReturnValue(size)
  }
  HTMLElement.prototype.setPointerCapture = () => undefined
  client = new OwnedQueryClient()
  client.setDefaultOptions({ queries: { retry: false } })
  marks = []
  api = new MockAdapter(AXIOS_INSTANCE)
  api.onGet(`${PATH}/files`).reply(200, { data: FILES })
  api.onGet(`${PATH}/marks`).reply(() => [200, { data: marks }])
  api.onPut(`${PATH}/position`).reply(200, { data: { ...begun(0.1), place: { section: 2, character: 900 } } })
  api.onPut(/\/bookmarks\/\d+\/\d+$/).reply(({ url }) => {
    const [, section, character] = /(\d+)\/(\d+)$/.exec(url!)!
    const mark = aBookmark(Number(section), Number(character))
    marks = [...marks, mark]

    return [200, { data: mark }]
  })
  api.onDelete(/\/api\/books\/marks\/.+/).reply(({ url }) => {
    marks = marks.filter(({ publicId }) => !url!.endsWith(publicId))

    return [204]
  })
})

afterEach(async () => {
  await noticesGone()
  cleanup()
  api.restore()
  client.dispose()
  useBookLookStore.setState(useBookLookStore.getInitialState())
  vi.useRealTimers()
  vi.restoreAllMocks()
})

describe('opening a book', () => {
  it('begins where the member stopped, with its sections counted from 1 and its highlights', async () => {
    marks = [aHighlight(2, 5, 30), aBookmark(2, 40)]
    await open({ reading: { ...begun(0.1), place: { section: 2, character: 900 } } })
    const [command] = engine().sent('open')

    expect(command).toMatchObject({ files: FILES.url, at: { section: 2, character: 900 }, rightToLeft: false })
    expect(command.sections.map(({ number, length }) => [number, length])).toEqual([[1, 1], [2, 2800], [3, 5600], [4, 300]])
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toEqual([
      { id: 'highlight-2-5', section: 2, start: 5, end: 30, color: 'yellow' },
    ]))
  })

  it('begins at a place that the address asks for, and forgets it with the first turn', async () => {
    await open({}, '?section=3&character=120&q=harbour')
    expect(engine().sent('open')[0].at).toEqual({ section: 3, character: 120 })

    say(seen('turn', HARBOUR))
    expect(screen.getByLabelText('Address')).toHaveTextContent('/reading/books/book-1/read?q=harbour')
  })

  it('shows cover and title while the server prepares the files, and asks again', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    let asked = 0
    api.onGet(`${PATH}/files`).reply(() => asked++ === 0 ? [503, {}, { 'retry-after': '2' }] : [200, { data: FILES }])
    api.onGet(PATH).reply(200, { data: detailsOf(aBook('book-1')) })
    mount()

    expect(await screen.findByRole('heading', { name: 'Fyrmesteren' })).toBeInTheDocument()
    expect(screen.getByText('Opening the book…')).toBeInTheDocument()
    await act(() => vi.advanceTimersByTimeAsync(2000))
    expect(await screen.findByRole('region', { name: 'Fyrmesteren' })).toBeInTheDocument()
  })

  it('says why a protected book does not open, and asks for no files', async () => {
    api.onGet(PATH).reply(200, { data: detailsOf(aBook('book-1', { state: 'protected' }), { sections: [], chapters: [], revision: null }) })
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('Protected against copying')
    expect(api.history.get.map(({ url }) => url)).not.toContain(`${PATH}/files`)
  })

  it('says what the server found when it was to prepare the book', async () => {
    api.onGet(PATH).reply(200, { data: detailsOf(aBook('book-1')) })
    api.onGet(`${PATH}/files`).reply(conflict('The book cannot be opened.', 'damaged'))
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('Damaged file')
  })

  it('reads the book again when the files have another text', async () => {
    api.onGet(PATH).replyOnce(200, { data: detailsOf(aBook('book-1')) })
      .onGet(PATH).reply(200, { data: detailsOf(aBook('book-1'), { revision: 'second', sections: [{ length: 77, linear: true, size: null, side: null }] }) })
    api.onGet(`${PATH}/files`).reply(200, { data: { ...FILES, revision: 'second' } })
    mount()
    await screen.findByRole('region', { name: 'Fyrmesteren' })

    expect(engine().sent('open')[0].sections).toMatchObject([{ number: 1, length: 77 }])
  })
})

describe('the place', () => {
  it('is reported after a turn with the end of the sight, and not after a look elsewhere', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    await open()
    say(seen('jump', HARBOUR))
    await act(() => vi.advanceTimersByTimeAsync(2000))
    expect(reports()).toEqual([])

    say(seen('turn', SECOND_PAGE))
    await act(() => vi.advanceTimersByTimeAsync(2000))
    expect(reports()).toEqual([
      { section: 2, character: 900, end: { section: 2, character: 1800 }, observedAt: expect.any(String) as string },
    ])
  })

  it('is told by the chapter, the share that is read and the minutes that are left', async () => {
    await open()
    const pages = screen.getByRole('region', { name: 'Fyrmesteren' })

    expect(within(pages).getByText('The Road North')).toBeVisible()
    expect(within(pages).getByText('10 %')).toBeVisible()
    expect(within(pages).getByText('1 minute left in this chapter')).toBeVisible()
    expect(screen.getByRole('slider', { name: 'Place in the book' })).toHaveAttribute('aria-valuetext', 'The Road North, 0\u00a0%')
  })

  it('is left by a key on the slider, which passes the pages in sight', async () => {
    await open()
    fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowRight' })

    expect(engine().sent('go').at(-1)?.to).toEqual({ share: 0.1 })
  })

  it('is found again with Backspace after a jump', async () => {
    await open()
    expect(screen.queryByRole('button', { name: /^Back to/ })).toBeNull()
    say(seen('jump', HARBOUR))
    expect(button('Back to The Road North, 0\u00a0%')).toBeInTheDocument()

    press('Backspace')
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 0 })
    say(seen('jump', FIRST_PAGE))
    expect(screen.queryByRole('button', { name: /^Back to/ })).toBeNull()
    expect(screen.getByLabelText('Address')).toHaveTextContent('/reading/books/book-1/read')
  })
})

describe('bookmarks', () => {
  it('stand at the first character in sight', async () => {
    await open()
    press('b')

    expect(await screen.findByText('The page is bookmarked')).toBeInTheDocument()
    expect(api.history.put.map(({ url }) => url)).toContain(`${PATH}/bookmarks/2/0`)
    expect(button('Remove the bookmark')).toHaveAttribute('data-on', 'true')
    say(seen('turn', SECOND_PAGE))
    expect(button('Bookmark this page')).toHaveAttribute('data-on', 'false')
  })

  it('go together with the key when several are in sight, and Undo brings all of them back', async () => {
    marks = [aBookmark(2, 10), aBookmark(2, 700, { note: 'Ask Ove' }), aBookmark(2, 900)]
    await open()
    await waitFor(() => expect(button('Remove the bookmark')).toBeInTheDocument())
    press('b')

    await screen.findByText('2 bookmarks were removed')
    expect(marks.map(({ start }) => start)).toEqual([900])
    fireEvent.click(button('Undo'))
    await screen.findByText('2 bookmarks are back')
    const sent = api.history.put.filter(({ url }) => url?.includes('/bookmarks/'))
    expect(sent.map(({ url, data }) => [url, data as string])).toEqual([
      [`${PATH}/bookmarks/2/10`, '{}'],
      [`${PATH}/bookmarks/2/700`, '{"note":"Ask Ove"}'],
    ])
  })
})

describe('words', () => {
  it('are highlighted in a color, and the selection ends', async () => {
    api.onPost(`${PATH}/highlights`).reply(({ data }) => {
      const { section, start, end } = JSON.parse(data as string) as { section: number; start: number; end: number }
      marks = [aHighlight(section, start, end)]

      return [201, { data: marks[0] }]
    })
    await open()
    say(selected(2, 5, 30, 'The lamp was in order'))
    fireEvent.click(button('Yellow highlight'))

    expect(engine().sent('select').at(-1)?.passage).toBeNull()
    await waitFor(() => expect(api.history.post.map(({ data }) => JSON.parse(data as string) as object)).toEqual([
      { section: 2, start: 5, end: 30, color: 'yellow' },
    ]))
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toMatchObject([{ id: 'highlight-2-5' }]))
  })

  it('are selected again when the server refuses the highlight', async () => {
    api.onPost(`${PATH}/highlights`).reply(conflict('A book holds 2,000 marks.', 'too_many_marks'))
    await open()
    say(selected(2, 5, 30, 'The lamp was in order'))
    fireEvent.click(button('Pink highlight'))

    expect(await screen.findByText('A book holds 2,000 marks.')).toBeInTheDocument()
    expect(engine().sent('select').at(-1)?.passage).toMatchObject({ section: 2, start: 5, end: 30 })
  })

  it('that are too many can be copied, and not highlighted', async () => {
    await open()
    say(selected(2, 0, 4001, 'x'.repeat(4001)))

    expect(screen.getByText('A highlight has at most 4,000 characters. Select less.')).toBeInTheDocument()
    expect(button('Blue highlight')).toBeDisabled()
    expect(button('Copy')).toBeEnabled()
  })

  it('open the bar of a pressed highlight, which goes with the next page', async () => {
    marks = [aHighlight(2, 5, 30, { color: 'green' })]
    await open()
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toHaveLength(1))
    say({ type: 'mark', mark: 'highlight-2-5', box: { left: 0, top: 200, width: 90, height: 20 }, hand: 'mouse' })

    expect(screen.getByRole('toolbar', { name: 'Green highlight' })).toBeInTheDocument()
    expect(engine().sent('choose').at(-1)?.mark).toBe('highlight-2-5')
    say(seen('turn', SECOND_PAGE))
    expect(screen.queryByRole('toolbar')).toBeNull()
  })
})

describe('links', () => {
  const press1 = { from: { section: 2, character: 28 }, label: '1', box: { left: 300, top: 400, width: 8, height: 16 }, hand: 'mouse' } as const

  it('show a note beside its number, which leads to its place and closes with Escape', async () => {
    await open()
    const note = {
      type: 'note',
      ...press1,
      to: { section: 2, character: 2700 },
      content: [[{ text: 'On ', bold: false, italic: false, raised: false }, { text: 'Tuesdays', bold: false, italic: true, raised: false }]],
    } as const
    say(note)
    expect(screen.getByRole('group', { name: 'Note 1' })).toHaveTextContent('On Tuesdays')
    press('Escape')
    expect(screen.queryByRole('group', { name: 'Note 1' })).toBeNull()

    say(note)
    fireEvent.pointerDown(screen.getByText('On'))
    expect(screen.getByRole('group', { name: 'Note 1' })).toBeInTheDocument()
    fireEvent.pointerDown(button('Search this book'))
    expect(screen.queryByRole('group', { name: 'Note 1' })).toBeNull()

    say(note)
    fireEvent.click(button('Go to the note'))
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 2700 })
  })

  it('jump inside of the book', async () => {
    await open()
    say({ type: 'link', ...press1, to: { section: 3, element: 'lamp' } })

    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 3, element: 'lamp' })
  })

  it('ask before they lead out of it, and the page that opens learns nothing of the app', async () => {
    const openWindow = vi.spyOn(window, 'open').mockReturnValue(null)
    await open()
    say({ type: 'link', ...press1, to: { address: 'https://books.baander.app/fyr?side=2' } })

    const dialog = screen.getByRole('dialog', { name: 'Open books.baander.app in the browser?' })
    expect(dialog).toHaveTextContent('https://books.baander.app/fyr?side=2')
    expect(openWindow).not.toHaveBeenCalled()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Open' }))
    expect(openWindow).toHaveBeenCalledExactlyOnceWith('https://books.baander.app/fyr?side=2', '_blank', 'noopener,noreferrer')
  })

  it('open no address that runs code', async () => {
    const openWindow = vi.spyOn(window, 'open')
    await open()
    say({ type: 'link', ...press1, to: { address: 'javascript:alert(1)' } })

    expect(screen.queryByRole('dialog')).toBeNull()
    expect(openWindow).not.toHaveBeenCalled()
  })
})

describe('a section that does not come', () => {
  it('is asked for under a new address first, and then leaves the choice to the member', async () => {
    await open()
    say({ type: 'section', section: 3, state: 'failed' })
    await waitFor(() => expect(engine().sent('retry')).toHaveLength(1))
    expect(api.history.get.filter(({ url }) => url === `${PATH}/files`)).toHaveLength(2)
    expect(screen.queryByText('This part of the book could not be loaded.')).toBeNull()

    say({ type: 'section', section: 3, state: 'failed' })
    expect(screen.getByRole('alert')).toHaveTextContent('This part of the book could not be loaded.')
    fireEvent.click(button('Retry'))
    expect(engine().sent('retry')).toHaveLength(2)
    say({ type: 'section', section: 3, state: 'shown' })
    expect(screen.queryByRole('alert')).toBeNull()
  })
})

describe('keys', () => {
  it('change the size of the text, which the device keeps', async () => {
    await open()
    press('+')
    press('+')
    expect(engine().sent('look').at(-1)?.look.size).toBe(22.5)
    press('0')
    expect(engine().sent('look').at(-1)?.look.size).toBe(18)
  })

  it('reach the pages from outside of them, but not from the panel', async () => {
    await open()
    act(() => (document.activeElement as HTMLElement).blur())
    fireEvent.keyDown(document.body, { key: 'ArrowRight' })
    expect(engine().sent('key').at(-1)).toMatchObject({ key: 'ArrowRight', shift: false })

    press('o')
    const chapter = screen.getByRole('button', { name: /^The Road North/ })
    expect(chapter).toHaveFocus()
    press('ArrowRight')
    expect(engine().sent('key')).toHaveLength(1)
  })

  it('leave the book with Escape once nothing else is open, and not while the words need it', async () => {
    await open()
    press('o')
    press('Escape')
    expect(screen.queryByRole('complementary')).toBeNull()

    const stay = (event: Event) => event.preventDefault()
    engine().element.addEventListener('keydown', stay, { capture: true })
    press('Escape')
    expect(screen.getByLabelText('Address')).toHaveTextContent('/read')
    engine().element.removeEventListener('keydown', stay, { capture: true })
    press('Escape')
    expect(await screen.findByText('All books')).toBeInTheDocument()
    expect(engine().isClosed).toBe(true)
  })
})

describe('the search', () => {
  const find = (start: number) => ({
    section: 2,
    words: [[start, start + 7]],
    chapter: 'The Road North',
    progress: 0.02,
    line: [{ text: 'In the ', match: false }, { text: 'harbour', match: true }],
  })

  it('lists the finds, marks them on the pages and leads to them', async () => {
    api.onGet(`${PATH}/search`).reply(({ params }) => {
      const { page } = params as { page: number }
      const meta = { current_page: page, last_page: 2, per_page: 100, total: 3 }

      return [200, { data: page === 1 ? [find(40), find(95)] : [find(2000)], meta }]
    })
    await open()
    fireEvent.click(button('Search this book'))
    fireEvent.change(screen.getByRole('textbox', { name: 'Words in the book' }), { target: { value: 'harbour' } })
    fireEvent.submit(screen.getByRole('search'))

    expect(await screen.findByText('3 finds')).toBeInTheDocument()
    expect(engine().sent('finds').at(-1)?.finds).toEqual([40, 95, 2000].map(start => ({ section: 2, start, end: start + 7 })))
    expect(screen.getByText('2 finds on these pages')).toBeInTheDocument()
    fireEvent.click(screen.getAllByRole('button', { name: /In the harbour/ })[2])
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 2000 })
  })
})

it('offers nothing to choose about the text of a book with a fixed layout', async () => {
  const plate = { length: 1, linear: true, size: [600, 800] as [number, number], side: null }
  api.onGet(PATH).reply(200, { data: detailsOf(aBook('book-1'), { sections: [plate, plate, plate], chapters: [] }) })
  mount()
  await screen.findByRole('region', { name: 'Fyrmesteren' })
  say(seen('open', { ...FIRST_PAGE, chapter: null }))
  fireEvent.keyDown(button('View'), { key: 'Enter' })

  expect(await screen.findByRole('menuitemradio', { name: 'Inverted' })).toBeInTheDocument()
  expect(screen.queryByRole('menuitemcheckbox', { name: 'Simple text' })).toBeNull()
  expect(screen.queryByText(/^Text size/)).toBeNull()
})
