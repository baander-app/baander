import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { Toaster } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { OwnedQueryClient } from '@/shared/live/query-client'
import type { BookEvent } from '../../../../../../book-view/src/index.ts'
import { noticesGone } from '../../../../../tests/notices'
import { render } from '../../../../../tests/test-utils'
import { FakeBookView, seen, selected } from '../../__tests__/fake-engine'
import { FakeServer, Refusal, type AskedOfServer } from '../../__tests__/fake-server'
import { aBook, aBookmark, aHighlight, begun, detailsOf } from '../../__tests__/fixtures'
import type { Book, BookDetail, BookMark } from '../../api/types'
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

let server: FakeServer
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
const reports = () => server.requests('PUT', `${PATH}/position`).map(({ body }) => body)
const button = (name: string | RegExp) => screen.getByRole('button', { name })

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
  server.on('GET', PATH, { data: detailsOf(aBook('book-1'), changes) })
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
  server = new FakeServer()
  server.on('GET', `${PATH}/files`, { data: FILES })
  server.on('GET', `${PATH}/marks`, () => ({ data: marks }))
  server.on('PUT', `${PATH}/position`, { data: { ...begun(0.1), place: { section: 2, character: 900 } } })
  server.on('PUT', /\/bookmarks\/\d+\/\d+$/, ({ path }: AskedOfServer) => {
    const [, section, character] = /(\d+)\/(\d+)$/.exec(path)!
    const mark = aBookmark(Number(section), Number(character))
    marks = [...marks, mark]

    return { data: mark }
  })
  server.on('DELETE', /^\/api\/books\/marks\//, ({ path }: AskedOfServer) => {
    marks = marks.filter(({ publicId }) => !path.endsWith(publicId))
  })
})

afterEach(async () => {
  await noticesGone()
  cleanup()
  server.close()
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
    server.on('GET', `${PATH}/files`, () => (
      asked++ === 0 ? new Refusal(503, 'Not ready', 'book_not_ready', { 'retry-after': '2' }) : { data: FILES }
    ))
    server.on('GET', PATH, { data: detailsOf(aBook('book-1')) })
    mount()

    expect(await screen.findByRole('heading', { name: 'Fyrmesteren' })).toBeInTheDocument()
    expect(screen.getByText('Opening the book…')).toBeInTheDocument()
    await act(() => vi.advanceTimersByTimeAsync(2000))
    expect(await screen.findByRole('region', { name: 'Fyrmesteren' })).toBeInTheDocument()
  })

  it('says why a protected book does not open, and asks for no files', async () => {
    server.on('GET', PATH, {
      data: detailsOf(aBook('book-1', { state: 'protected' }), { sections: [], chapters: [], revision: null }),
    })
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('Protected against copying')
    expect(server.requests('GET', `${PATH}/files`)).toEqual([])
  })

  it('says what the server found when it was to prepare the book', async () => {
    server.on('GET', PATH, { data: detailsOf(aBook('book-1')) })
    server.on('GET', `${PATH}/files`, new Refusal(409, 'The book cannot be opened.', 'damaged'))
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('Damaged file')
  })

  it('reads the book again when the files have another text', async () => {
    const changed = { revision: 'second', sections: [{ length: 77, linear: true, size: null, side: null }] }
    let asked = 0
    server.on('GET', PATH, () => ({ data: detailsOf(aBook('book-1'), asked++ === 0 ? {} : changed) }))
    server.on('GET', `${PATH}/files`, { data: { ...FILES, revision: 'second' } })
    mount()
    await screen.findByRole('region', { name: 'Fyrmesteren' })

    expect(engine().sent('open')[0].sections).toMatchObject([{ number: 1, length: 77 }])
  })
})

describe('a text that changes while the book is open', () => {
  /** The server has the second text from the next request on, and refuses places in the first one. */
  const change = (refused: 'position' | 'highlights') => {
    const second = { revision: 'second', reading: { ...begun(0.4), place: { section: 3, character: 7 } } }
    server.on('GET', PATH, { data: detailsOf(aBook('book-1'), second) })
    server.on('GET', `${PATH}/files`, { data: { ...FILES, url: '/api/books/files/book-1/second/', revision: 'second' } })
    server.on(refused === 'position' ? 'PUT' : 'POST', `${PATH}/${refused}`, new Refusal(409, 'The text has changed.', 'book_changed'))
  }

  it('is loaded again when the server refuses a place, and opens where the server has found it', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    await open({}, '?section=2&character=120')
    const before = engine()
    change('position')
    say(seen('turn', SECOND_PAGE))
    await act(() => vi.advanceTimersByTimeAsync(1100))
    await waitFor(() => expect(engine()).not.toBe(before))

    expect(engine().sent('open')[0]).toMatchObject({ files: '/api/books/files/book-1/second/', at: { section: 3, character: 7 } })
    expect(screen.getByText('The text of this book has changed. It was loaded again.')).toBeInTheDocument()
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(reports()).toHaveLength(1)
  })

  it('is loaded again when the renewed address names it, at the place where the member read on to', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    server.on('GET', `${PATH}/files`, { data: { ...FILES, expiresAt: new Date(Date.now() + 60_000).toISOString() } })
    await open({}, '?section=2&character=120')
    const before = engine()
    say(seen('turn', SECOND_PAGE))
    await act(() => vi.advanceTimersByTimeAsync(1100))
    marks = [aHighlight(3, 5, 30)]
    change('position')
    await act(() => vi.advanceTimersByTimeAsync(60_000))
    await waitFor(() => expect(engine()).not.toBe(before))

    expect(engine().sent('open')[0]).toMatchObject({ files: '/api/books/files/book-1/second/', at: { section: 3, character: 7 } })
    expect(screen.getByText('The text of this book has changed. It was loaded again.')).toBeInTheDocument()
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toMatchObject([{ id: 'highlight-3-5' }]))
  })

  it('says so when it cannot be loaded again', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    await open()
    change('position')
    server.on('GET', PATH, new Refusal(500, 'Out of order'))
    say(seen('turn', SECOND_PAGE))
    await act(() => vi.advanceTimersByTimeAsync(5000))

    expect(await screen.findByText('The book could not be loaded.')).toBeInTheDocument()
    expect(button('Retry')).toBeEnabled()
  })

  it('is told once when a highlight is refused, and the words are not selected again', async () => {
    await open()
    const before = engine()
    change('highlights')
    say(selected(2, 5, 30, 'The lamp was in order'))
    fireEvent.click(button('Green highlight'))
    await waitFor(() => expect(engine()).not.toBe(before))

    expect(await screen.findByText('The text of this book has changed. It was loaded again.')).toBeInTheDocument()
    expect(screen.queryByText('The text has changed.')).toBeNull()
    expect(before.sent('select').every(({ passage }) => passage === null)).toBe(true)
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
      {
        section: 2,
        character: 900,
        end: { section: 2, character: 1800 },
        revision: 'first',
        observedAt: expect.any(String) as string,
      },
    ])
  })

  it('is reported after a look of 20 seconds, and not at the end of the book or in its notes', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    await open()
    say(seen('jump', { section: 3, from: 4700, to: 5600, share: [0.9, 1], chapter: 2 }))
    await act(() => vi.advanceTimersByTimeAsync(25_000))
    say(seen('jump', { section: 4, from: 0, to: 300, share: [1, 1], chapter: 2 }))
    await act(() => vi.advanceTimersByTimeAsync(25_000))
    expect(reports()).toEqual([])

    say(seen('jump', HARBOUR))
    await act(() => vi.advanceTimersByTimeAsync(15_000))
    expect(reports()).toEqual([])
    // Another width of the pages is no other place.
    say(seen('layout', { ...HARBOUR, to: 500 }))
    await act(() => vi.advanceTimersByTimeAsync(5_500))
    // The report follows a second later.
    await act(() => vi.advanceTimersByTimeAsync(1100))
    expect(reports()).toMatchObject([{ section: 3, character: 0 }])
  })

  it('is said at every turn, also when chapter and share stay the same', async () => {
    await open()
    const [announced] = within(screen.getByRole('region', { name: 'Fyrmesteren' })).getAllByRole('status')
    const said = [announced.textContent]
    for (const from of [900, 1000, 1100]) {
      say(seen('turn', { section: 2, from, to: from + 100, share: [0.1, 0.102] }))
      said.push(announced.textContent)
    }

    expect(said.slice(1).map(text => text?.trim())).toEqual(Array(3).fill('The Road North, 10\u00a0%'))
    expect(said.every((text, turn) => text !== said[turn - 1])).toBe(true)
  })

  it('is stored without reading the marks again', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    await open()
    for (const from of [900, 1000]) {
      say(seen('turn', { section: 2, from, to: from + 100, share: [0.1, 0.102] }))
      await act(() => vi.advanceTimersByTimeAsync(1100))
    }

    expect(reports()).toHaveLength(2)
    expect(server.requests('GET', `${PATH}/marks`)).toHaveLength(1)
  })

  it('stays open when the server puts off the renewal of its files', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    server.on('GET', `${PATH}/files`, { data: { ...FILES, expiresAt: new Date(Date.now() + 60_000).toISOString() } })
    await open()
    server.on('GET', `${PATH}/files`, new Refusal(429, 'Too many requests'))
    await act(() => vi.advanceTimersByTimeAsync(65_000))

    expect(server.requests('GET', `${PATH}/files`).length).toBeGreaterThan(1)
    expect(screen.getByRole('region', { name: 'Fyrmesteren' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('is told by the chapter, the share that is read and the minutes that are left', async () => {
    await open()
    const pages = screen.getByRole('region', { name: 'Fyrmesteren' })

    expect(within(pages).getByText('The Road North')).toBeVisible()
    expect(within(pages).getByText('10 %')).toBeVisible()
    expect(within(pages).getByText('1 minute left in this chapter')).toBeVisible()
    expect(screen.getByRole('slider', { name: 'Place in the book' })).toHaveAttribute('aria-valuetext', 'The Road North, 10\u00a0%')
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
    // The share is the one that the lower bar showed there.
    expect(button('Back to The Road North, 10\u00a0%')).toBeInTheDocument()

    press('Backspace')
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 0 })
    say(seen('jump', FIRST_PAGE))
    expect(screen.queryByRole('button', { name: /^Back to/ })).toBeNull()
    expect(screen.getByLabelText('Address')).toHaveTextContent('/reading/books/book-1/read')
  })
})

it('names the way back to pages before the first chapter, whose share would say nothing', async () => {
  const COVER = { section: 1, from: 0, to: 1, share: [0, 0.0001] as [number, number], chapter: null }
  await open()
  say(seen('jump', COVER))
  say(seen('jump', HARBOUR))
  expect(button('Back to the beginning')).toHaveTextContent('Back to the beginning')
  // A preface behind the cover has a place of its own.
  say(seen('jump', { section: 1, from: 200, to: 400, share: [0.02, 0.05], chapter: null }))
  say(seen('jump', HARBOUR))
  expect(button('Back to 5\u00a0%')).toBeInTheDocument()
})

it('names the chapter that was chosen, also when it begins on the second page, until the next turn', async () => {
  await open()
  const end = { section: 3, character: 400 }
  const pages = { ...seen('jump', { section: 2, from: 2500, to: 2800, share: [0.3, 0.38] }), end, held: { section: 3, character: 0 }, chapter: 2 }
  say(pages)
  const name = () => screen.getByRole('slider').getAttribute('aria-valuetext')
  expect(name()).toBe('The Harbour, 38\u00a0%')
  expect(screen.getAllByText('The Harbour').length).toBeGreaterThan(0)

  say({ ...pages, by: 'turn', held: pages.start, chapter: 0 })
  expect(name()).toBe('The Road North, 38\u00a0%')
  say(seen('jump', FIRST_PAGE))
  // The way back leads to the place that had the name.
  expect(button('Back to The Road North, 38\u00a0%')).toBeInTheDocument()
})

it('has no search and no minutes for a book of pictures', async () => {
  const picture = { length: 1, linear: true, size: null, side: null }
  await open({ sections: [picture, picture, picture, picture], characterCount: 4, chapters: [{ title: 'Winter', depth: 0, place: { section: 1, character: 0 } }] })
  expect(screen.queryByRole('button', { name: 'Search this book' })).toBeNull()
  expect(screen.queryByText(/left in this chapter/)).toBeNull()
  // The key is the browser's.
  expect(fireEvent.keyDown(document.body, { key: 'f', ctrlKey: true })).toBe(true)

  fireEvent.keyDown(document.body, { key: 'o' })
  expect(screen.getAllByRole('tab').map(({ textContent }) => textContent)).toEqual(['Contents', 'Bookmarks'])
  fireEvent.mouseDown(screen.getByRole('tab', { name: 'Bookmarks' }))
  expect(await screen.findByText(/^No bookmarks yet/)).not.toHaveTextContent('select words')
})

describe('bookmarks', () => {
  it('stand at the word that stays in sight when the pages get another width', async () => {
    await open()
    say(seen('layout', { section: 2, from: 400, to: 1000, share: [0.05, 0.12], held: 900 }))
    press('b')

    await screen.findByRole('button', { name: 'Add a note' })
    expect(server.requests('PUT', `${PATH}/bookmarks/2/900`)).toHaveLength(1)
    say(seen('layout', SECOND_PAGE))
    expect(button('Remove the bookmark')).toBeInTheDocument()
  })

  it('stand at the first character in sight', async () => {
    await open()
    press('b')

    expect(await screen.findByRole('button', { name: 'Add a note' })).toBeInTheDocument()
    expect(server.requests('PUT', `${PATH}/bookmarks/2/0`)).toHaveLength(1)
    expect(button('Remove the bookmark')).toHaveAttribute('data-on', 'true')
    say(seen('turn', SECOND_PAGE))
    expect(screen.queryByRole('button', { name: 'Add a note' })).toBeNull()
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
    expect(server.requests('PUT', /\/bookmarks\//)).toMatchObject([
      { path: `${PATH}/bookmarks/2/10`, body: { revision: 'first' } },
      { path: `${PATH}/bookmarks/2/700`, body: { note: 'Ask Ove', revision: 'first' } },
    ])
  })
})

describe('words', () => {
  it('are highlighted in a color, and the selection ends', async () => {
    server.on('POST', `${PATH}/highlights`, ({ body }: AskedOfServer) => {
      const { section, start, end } = body as { section: number; start: number; end: number }
      marks = [aHighlight(section, start, end)]

      return { data: marks[0] }
    })
    await open()
    say(selected(2, 5, 30, 'The lamp was in order'))
    fireEvent.click(button('Yellow highlight'))

    expect(engine().sent('select').at(-1)?.passage).toBeNull()
    await waitFor(() => expect(server.requests('POST', `${PATH}/highlights`).map(({ body }) => body)).toEqual([
      { section: 2, start: 5, end: 30, color: 'yellow', revision: 'first' },
    ]))
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toMatchObject([{ id: 'highlight-2-5' }]))
  })

  it('are selected again when the server refuses the highlight', async () => {
    server.on('POST', `${PATH}/highlights`, new Refusal(409, 'A book holds 2,000 marks.', 'too_many_marks'))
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

describe('a tap at the edge', () => {
  const turns = () => engine().sent('turn').map(({ by }) => by)
  const isRested = () => document.querySelector('[data-paper]')!.hasAttribute('data-rested')

  it('turns to that side, and brings or hides the bars where no page follows', async () => {
    await open()
    say(seen('turn', SECOND_PAGE))
    say({ type: 'tap', zone: 'right', hand: 'finger' })
    say({ type: 'tap', zone: 'left', hand: 'finger' })
    expect(turns()).toEqual([1, -1])

    say(seen('turn', { ...SECOND_PAGE, share: [0.9, 1] }))
    const before = isRested()
    say({ type: 'tap', zone: 'right', hand: 'finger' })
    expect(turns()).toEqual([1, -1])
    expect(isRested()).toBe(!before)
  })
})

describe('a press beside a highlight', () => {
  it.each(['mouse', 'finger'] as const)('closes its bar and does nothing else (%s)', async hand => {
    marks = [aHighlight(2, 5, 30, { color: 'green' })]
    await open()
    await waitFor(() => expect(engine().sent('marks').at(-1)?.marks).toHaveLength(1))
    say({ type: 'mark', mark: 'highlight-2-5', box: { left: 0, top: 200, width: 90, height: 20 }, hand })
    expect(screen.getByRole('toolbar', { name: 'Green highlight' })).toBeInTheDocument()
    say({ type: 'tap', zone: 'right', hand })

    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(engine().sent('choose').at(-1)?.mark).toBeNull()
    expect(engine().sent('turn')).toEqual([])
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
    say(seen('layout', FIRST_PAGE))
    expect(screen.getByRole('group', { name: 'Note 1' })).toBeInTheDocument()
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
    expect(server.requests('GET', `${PATH}/files`)).toHaveLength(2)
    expect(screen.queryByText('This part of the book could not be loaded.')).toBeNull()

    say({ type: 'section', section: 3, state: 'failed' })
    expect(screen.getByRole('alert')).toHaveTextContent('This part of the book could not be loaded.')
    fireEvent.click(button('Retry'))
    expect(engine().sent('retry')).toHaveLength(2)
    say({ type: 'section', section: 3, state: 'shown' })
    expect(screen.queryByRole('alert')).toBeNull()
  })
})

describe('pictures that do not come', () => {
  const spoken = (text: string) => screen.queryAllByRole('status').some(({ textContent }) => textContent?.trim() === text)

  it('are asked for under a new address first, and a screen reader hears once what became of them', async () => {
    await open()
    say({ type: 'pictures', loading: 1, failed: 0 })
    expect(spoken('Loading the picture…')).toBe(true)
    say({ type: 'pictures', loading: 0, failed: 1 })
    await waitFor(() => expect(engine().sent('retry')).toHaveLength(1))
    expect(server.requests('GET', `${PATH}/files`)).toHaveLength(2)
    expect(spoken('The picture could not be loaded.')).toBe(false)

    say({ type: 'pictures', loading: 1, failed: 0 })
    say({ type: 'pictures', loading: 0, failed: 1 })
    expect(spoken('The picture could not be loaded.')).toBe(true)
    // Another try is that of the member, in the place of the picture.
    expect(engine().sent('retry')).toHaveLength(1)
    expect(server.requests('GET', `${PATH}/files`)).toHaveLength(2)

    say({ type: 'pictures', loading: 0, failed: 0 })
    say({ type: 'pictures', loading: 0, failed: 2 })
    await waitFor(() => expect(engine().sent('retry')).toHaveLength(2))
    say({ type: 'pictures', loading: 0, failed: 2 })
    expect(spoken('2 pictures could not be loaded.')).toBe(true)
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

it('keeps its bars away while a picture is enlarged, and leads back with a button and with Escape', async () => {
  await open()
  const region = screen.getByRole('region', { name: 'Fyrmesteren' })
  expect(engine().sent('open')[0]).toMatchObject({ enlarges: true })
  expect(region).not.toHaveAttribute('data-rested')
  say({ type: 'enlarged', part: 'picture' })
  expect(region).toHaveAttribute('data-rested')
  expect(screen.getByText('The picture is enlarged')).toBeInTheDocument()
  fireEvent.click(button('Whole page'))
  expect(engine().sent('key').at(-1)).toMatchObject({ key: 'Escape' })
  say({ type: 'enlarged', part: null })
  expect(region).not.toHaveAttribute('data-rested')
  expect(screen.queryByRole('button', { name: 'Whole page' })).toBeNull()

  say({ type: 'enlarged', part: 'table' })
  const keys = engine().sent('key').length
  fireEvent.keyDown(document.body, { key: 'Escape' })
  expect(engine().sent('key')).toHaveLength(keys + 1)
  expect(screen.getByLabelText('Address')).toHaveTextContent(/\/read$/)
})

describe('the end of a book', () => {
  const SERIES = { series: 'Fyrtårnet', seriesNumber: '2' }
  const CHAPTER_END = { section: 3, from: 4800, to: 5000, share: [0.9, 0.95] as [number, number] }
  const listed = (...books: Book[]) => server.on('GET', '/api/books', {
    data: books,
    meta: { current_page: 1, last_page: 1, per_page: 100, total: books.length },
  })

  it('offers the next book of the series that can be read on the last page of the text, in front of its licence', async () => {
    const before = aBook('book-0', { ...SERIES, seriesNumber: '1' })
    const damaged = aBook('book-2', { ...SERIES, seriesNumber: '2.5', state: 'damaged' })
    const next = aBook('book-3', { ...SERIES, seriesNumber: '3', title: 'Lygten' })
    listed(before, aBook('book-1', SERIES), damaged, next)
    await open({ ...SERIES, backMatter: { section: 3, character: 5000 } })
    expect(server.requests('GET', '/api/books')).toEqual([])
    say(seen('turn', CHAPTER_END))

    const offer = await screen.findByRole('button', { name: 'Next book Lygten' })
    expect(server.requests('GET', '/api/books')).toMatchObject([
      { query: { series: 'Fyrtårnet', library: 'shelf', sort: 'number_asc', limit: '100' } },
    ])
    server.on('GET', '/api/books/book-3', { data: detailsOf(next) })
    fireEvent.click(offer)
    await waitFor(() => expect(screen.getByLabelText('Address')).toHaveTextContent('/reading/books/book-3/read'))
  })

  it.each([
    ['without a series', {}, []],
    ['that is the last of its series', SERIES, [aBook('book-0', SERIES), aBook('book-1', SERIES)]],
    ['whose next one is damaged', SERIES, [aBook('book-1', SERIES), aBook('book-2', { ...SERIES, state: 'damaged' })]],
  ])('leads from a book %s to all books', async (_, changes, books) => {
    listed(...books)
    await open(changes)
    say(seen('turn', { section: 3, from: 5000, to: 5600, share: [0.95, 1] }))
    fireEvent.click(await screen.findByRole('button', { name: 'All books' }))
    expect(screen.getByLabelText('Address')).toHaveTextContent(/^\/reading\/books$/)
    expect(screen.queryByRole('button', { name: /^Next book/ })).toBeNull()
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
    server.on('GET', `${PATH}/search`, ({ query }: AskedOfServer) => {
      const page = Number(query.page)
      const meta = { current_page: page, last_page: 2, per_page: 100, total: 3 }

      return { data: page === 1 ? [find(40), find(95)] : [find(2000)], meta }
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

  it('outlines a phrase as a whole, and leads to it and not to the same small words before it', async () => {
    // "the door, … the lamp of the harbour … of"
    const words = [[10, 13], [60, 63], [64, 68], [69, 71], [72, 75], [76, 83], [95, 97]]
    server.on('GET', `${PATH}/search`, { data: [{ ...find(60), words }], meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 } })
    await open({}, '?q=the+lamp+of+the+harbour')
    const strip = within(await screen.findByRole('group', { name: 'Finds' }))
    expect(engine().sent('finds').at(-1)?.finds).toEqual([{ section: 2, start: 60, end: 83 }])
    fireEvent.click(strip.getByRole('button', { name: 'Next find' }))
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 60 })
  })

  it('leads from find to find with the strip in the lower bar, and marks the chosen one', async () => {
    server.on('GET', `${PATH}/search`, { data: [find(40), find(95), find(2000)], meta: { current_page: 1, last_page: 1, per_page: 100, total: 3 } })
    await open({}, '?q=harbour')
    const strip = within(await screen.findByRole('group', { name: 'Finds' }))
    expect(screen.getByRole('group', { name: 'Finds' })).toHaveTextContent('3 finds')
    fireEvent.click(strip.getByRole('button', { name: 'Next find' }))
    expect(strip.getByRole('status')).toHaveTextContent('1 of 3')
    fireEvent.keyDown(document.body, { key: 'F3' })
    expect(engine().sent('go').at(-1)?.to).toEqual({ section: 2, character: 95 })
    expect(engine().sent('finds').at(-1)?.finds.map(({ chosen }) => chosen ?? false)).toEqual([false, true, false])
    fireEvent.keyDown(document.body, { key: 'F3', shiftKey: true })
    expect(strip.getByRole('status')).toHaveTextContent('1 of 3')

    fireEvent.click(strip.getByRole('button', { name: 'End the search' }))
    expect(screen.queryByRole('group', { name: 'Finds' })).toBeNull()
    expect(engine().sent('finds').at(-1)?.finds).toEqual([])
    expect(screen.getByLabelText('Address')).toHaveTextContent(/\/read$/)
  })
})

it('has the contents as one stop of the Tab key, and moves in them with the arrows', async () => {
  const place = (character: number) => ({ section: 3, character })
  const chapters = [
    { title: 'The Road North', depth: 1, place: { section: 2, character: 0 } },
    { title: 'Part two', depth: 0, place: null },
    { title: 'The Harbour', depth: 1, place: place(0) },
    { title: 'The Lamp', depth: 1, place: place(4000) },
  ]
  await open({ chapters })
  press('o')
  const list = within(screen.getByRole('list', { name: 'Contents' }))
  const stops = () => list.getAllByRole('button').filter(({ tabIndex }) => tabIndex === 0).map(({ textContent }) => textContent)
  expect(stops()).toEqual([expect.stringMatching(/^The Road North/)])
  expect(document.activeElement).toHaveTextContent('The Road North')

  press('ArrowUp')
  expect(document.activeElement).toHaveTextContent('The Road North')
  press('ArrowDown')
  expect(document.activeElement).toHaveTextContent('The Harbour')
  press('End')
  expect(document.activeElement).toHaveTextContent('The Lamp')
  expect(stops()).toEqual([expect.stringMatching(/^The Lamp/)])
  press('Home')
  expect(document.activeElement).toHaveTextContent('The Road North')
  expect(engine().sent('key')).toEqual([])
})

it('offers the typefaces beside that of the publisher, and only one of them with more room', async () => {
  // An earlier version stored the face that was chosen before the switch for simple text went off.
  useBookLookStore.setState({ looks: { '': { simple: false, typeface: 'serif' } } })
  await open()
  const lastLook = () => engine().sent('look').at(-1)?.look
  fireEvent.click(button('View'))
  const faces = within(await screen.findByRole('radiogroup', { name: 'Typeface' }))
  expect(faces.getAllByRole('radio').map(({ textContent }) => textContent)).toEqual(['As printed', 'Sans-serif', 'Serif', 'Easy to read'])
  expect(faces.getByRole('radio', { name: 'As printed' })).toBeChecked()
  expect(screen.queryByRole('switch')).toBeNull()

  fireEvent.click(faces.getByRole('radio', { name: 'Serif' }))
  expect(lastLook()).toMatchObject({ simple: true, simpleFont: expect.stringMatching(/^"Literata Variable", /) })
  expect(lastLook()?.simpleSpacing).toBeUndefined()

  fireEvent.click(faces.getByRole('radio', { name: 'Easy to read' }))
  expect(lastLook()?.simpleFont).toMatch(/^"Atkinson Hyperlegible Next Variable", /)
  expect(lastLook()?.simpleSpacing).toEqual({ letters: 0.05, words: 0.18 })
  fireEvent.click(faces.getByRole('radio', { name: 'As printed' }))
  expect(lastLook()?.simple).toBe(false)
  expect(useBookLookStore.getState().looks['']).toMatchObject({ simple: false, typeface: 'readable' })
})

it('offers nothing to choose about the text of a book with a fixed layout', async () => {
  const plate = { length: 1, linear: true, size: [600, 800] as [number, number], side: null }
  server.on('GET', PATH, { data: detailsOf(aBook('book-1'), { sections: [plate, plate, plate], chapters: [] }) })
  mount()
  await screen.findByRole('region', { name: 'Fyrmesteren' })
  say(seen('open', { ...FIRST_PAGE, chapter: null }))
  fireEvent.click(button('View'))

  expect(await screen.findByRole('radio', { name: 'Inverted' })).toBeInTheDocument()
  expect(screen.queryByRole('radiogroup', { name: 'Typeface' })).toBeNull()
  expect(screen.queryByText(/^Text size/)).toBeNull()
})
