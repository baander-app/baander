import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { playSpokenItem, spokenControls } from '@/features/player/services/spoken-controls'
import { spokenTime } from '@/features/player/stores/player-time-tracker'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import { aBook, aGroup, bookDetails, chaptersOf, FINISHED, HOUR, NOT_BEGUN, stoppedAt } from '../../__tests__/fixtures'
import type { Audiobook, AudiobookDetail, BookGroup } from '../../api/types'
import { AudiobooksHomePage } from '../AudiobooksHomePage'
import { AuthorsPage, BookSeriesPage } from '../BookGroupsPage'
import { BookPage } from '../BookPage'
import { AuthorPage, SeriesPage } from '../BooksOfGroupPage'
import { BooksPage } from '../BooksPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn() },
}))
vi.mock('@/features/player/services/spoken-controls', () => ({
  playSpokenItem: vi.fn(async () => undefined),
  spokenControls: { setPlaying: vi.fn(async () => undefined) },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const play = vi.mocked(playSpokenItem)

const server: {
  books: Audiobook[]
  started: Audiobook[]
  authors: BookGroup[]
  series: BookGroup[]
  opened: AudiobookDetail | null
} = { books: [], started: [], authors: [], series: [], opened: null }

const PAGES = [
  { path: '/audiobooks', element: <AudiobooksHomePage /> },
  { path: '/audiobooks/books', element: <BooksPage /> },
  { path: '/audiobooks/books/:bookId', element: <BookPage /> },
  { path: '/audiobooks/authors', element: <AuthorsPage /> },
  { path: '/audiobooks/authors/:name', element: <AuthorPage /> },
  { path: '/audiobooks/series', element: <BookSeriesPage /> },
  { path: '/audiobooks/series/:name', element: <SeriesPage /> },
]

async function answer(url: string) {
  if (url === '/api/user/continue-listening') return pageOf(server.started)
  if (url === '/api/audiobooks') return pageOf(server.books)
  if (url === '/api/audiobooks/authors') return pageOf(server.authors)
  if (url === '/api/audiobooks/series') return pageOf(server.series)
  if (server.opened) return { data: server.opened }
  throw refusedWith(404, 'Not found')
}

/** The menu of the element, as the right mouse button opens it. */
async function openMenu(user: ReturnType<typeof userEvent.setup>, element: HTMLElement) {
  await user.pointer({ keys: '[MouseRight]', target: element })
  return within(await screen.findByRole('menu'))
}

const openedItem = (publicId: string): SpokenItemResource => (
  { publicId, title: publicId, byline: null, coverUrl: null, duration: 1_800, files: [], chapters: [] }
)

const names = (cards: HTMLElement[]) => cards.map(card => card.getAttribute('aria-label'))

beforeEach(() => {
  Object.assign(server, { books: [aBook()], started: [], authors: [], series: [], opened: null })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  useSelectionStore.getState().clear()
  useSpokenStore.getState().close()
  // Nothing has a size in jsdom, and a virtual list draws the rows that fit into one.
  vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(480)
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  vi.clearAllMocks()
})

describe('the home of Audiobooks', () => {
  it('shows what is left of the started books, and goes on with one on a click', async () => {
    const user = userEvent.setup()
    server.started = [aBook({ listening: stoppedAt(4 * HOUR) })]
    renderAt('/audiobooks', PAGES)
    const shelf = within(await screen.findByRole('region', { name: 'Continue Listening' }))

    const cover = await shelf.findByRole('button', { name: 'Continue Salt Road by Bodil Kjer' })
    expect(shelf.getByText('5 h 42 min left')).toBeInTheDocument()
    expect(shelf.getByRole('link', { name: 'Salt Road' })).toHaveAttribute('href', '/audiobooks/books/salt-road')
    await user.click(cover)

    expect(play).toHaveBeenCalledWith('salt-road', undefined)
  })

  it('takes a book that was marked as finished out of Continue Listening before the server lists them again', async () => {
    const user = userEvent.setup()
    const book = aBook({ listening: stoppedAt(4 * HOUR) })
    Object.assign(server, { started: [book], books: [book] })
    put.mockResolvedValue({ data: { data: FINISHED } })
    renderAt('/audiobooks', PAGES)
    const shelf = within(await screen.findByRole('region', { name: 'Continue Listening' }))
    const card = await shelf.findByRole('article', { name: 'Salt Road by Bodil Kjer' })
    const added = within(screen.getByRole('region', { name: 'Recently added' }))
    expect(await added.findByText('5 h 42 min left')).toBeInTheDocument()
    get.mockReturnValue(new Promise(() => undefined))

    const menu = await openMenu(user, card)
    expect(menu.getAllByRole('menuitem').map(item => item.textContent))
      .toEqual(['Continue', 'Open', 'Mark as finished', 'Mark as not started'])
    await user.click(menu.getByRole('menuitem', { name: 'Mark as finished' }))

    expect(await shelf.findByText('Nothing to continue yet.')).toBeInTheDocument()
    expect(added.getByText('Finished')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith('/api/audiobooks/salt-road/finished', { finished: true })
  })

  it('has a shelf of series only when there is one, and leads to the books of an author', async () => {
    server.authors = [aGroup('Bodil Kjer'), aGroup('Ellen/Winther', { bookCount: 1 })]
    renderAt('/audiobooks', PAGES)

    const authors = within(await screen.findByRole('region', { name: 'Authors' }))
    expect(authors.getByRole('link', { name: 'Bodil Kjer' })).toHaveAttribute('href', '/audiobooks/authors/Bodil%20Kjer')
    expect(authors.getByRole('link', { name: 'Ellen/Winther' })).toHaveAttribute('href', '/audiobooks/authors/Ellen%2FWinther')
    expect(within(authors.getByRole('article', { name: 'Ellen/Winther' })).getByText('1 book')).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Series' })).toBeNull()
  })

  it('offers to load again what could not be loaded', async () => {
    const user = userEvent.setup()
    get.mockRejectedValue(refusedWith(404, 'Not found'))
    renderAt('/audiobooks', PAGES)
    const added = within(screen.getByRole('region', { name: 'Recently added' }))
    expect(await added.findByRole('alert')).toHaveTextContent('Audiobooks could not be loaded.')

    get.mockImplementation(async url => ({ data: await answer(url) }))
    await user.click(added.getByRole('button', { name: 'Retry' }))

    expect(await added.findByRole('article', { name: 'Salt Road by Bodil Kjer' })).toBeInTheDocument()
  })
})

describe('a book among others', () => {
  it('is selected by a click and opened by Enter', async () => {
    const user = userEvent.setup()
    const { router } = renderAt('/audiobooks/books', PAGES)
    const cover = await screen.findByRole('button', { name: 'Preview Salt Road by Bodil Kjer' })

    await user.click(cover)
    expect(useSelectionStore.getState()).toMatchObject({ selectedType: 'audiobook', selectedId: 'salt-road' })
    expect(cover).toHaveAttribute('aria-pressed', 'true')

    await user.keyboard('{Enter}')
    expect(router.state.location.pathname).toBe('/audiobooks/books/salt-road')
  })

  it('offers the opposite mark for a finished book, and plays it from the menu', async () => {
    const user = userEvent.setup()
    server.books = [aBook({ listening: FINISHED })]
    put.mockResolvedValue({ data: { data: NOT_BEGUN } })
    renderAt('/audiobooks/books', PAGES)
    const card = await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' })
    expect(within(card).getByText('Finished')).toBeInTheDocument()

    await user.click((await openMenu(user, card)).getByRole('menuitem', { name: 'Play' }))
    expect(play).toHaveBeenCalledWith('salt-road', undefined)

    get.mockReturnValue(new Promise(() => undefined))
    await user.click((await openMenu(user, card)).getByRole('menuitem', { name: 'Mark as not finished' }))
    expect(await within(card).findByText('9 h 42 min')).toBeInTheDocument()
  })
})

describe('all audiobooks', () => {
  it('asks the server for the words and the order, and begins another list at its first page', async () => {
    const user = userEvent.setup()
    get.mockImplementation(async (_, config) => {
      const { page } = config?.params as { page: number }
      return { data: pageOf(server.books, { current_page: page, last_page: 3 }) }
    })
    const { router } = renderAt('/audiobooks/books?sort=added_desc&page=2', PAGES)
    await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' })
    server.books = []

    await user.type(screen.getByRole('textbox', { name: 'Search audiobooks' }), 'passer{Enter}')

    expect(await screen.findByText(/^No audiobook has these words/)).toBeInTheDocument()
    expect(get).toHaveBeenLastCalledWith('/api/audiobooks', expect.objectContaining({
      params: { page: 1, limit: 50, sort: 'added_desc', q: 'passer' },
    }))
    expect(router.state.location.search).toBe('?sort=added_desc&q=passer')
  })

  it('goes to the last page when the asked one no longer exists', async () => {
    get.mockImplementation(async (_, config) => {
      const { page } = config?.params as { page: number }
      return { data: pageOf([aBook()], { current_page: page, last_page: 2 }) }
    })
    const { router } = renderAt('/audiobooks/books?page=9', PAGES)

    await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' })
    expect(router.state.location.search).toBe('?page=2')
  })
})

describe('the books of a series', () => {
  it('stand in the order of the server, each with its place', async () => {
    const volume = (publicId: string, seriesPlace: string) => (
      aBook({ publicId, title: publicId, series: 'Tides', seriesPlace })
    )
    server.books = [volume('Low Water', '2'), volume('Slack Tide', '2.5'), volume('Spring Tide', '3')]
    renderAt('/audiobooks/series/Tides', PAGES)

    const cards = await screen.findAllByRole('article')
    expect(names(cards)).toEqual(['Low Water by Bodil Kjer', 'Slack Tide by Bodil Kjer', 'Spring Tide by Bodil Kjer'])
    expect(cards.map(card => within(card).getByText(/^Book /).textContent)).toEqual(['Book 2', 'Book 2.5', 'Book 3'])
    expect(get).toHaveBeenCalledWith('/api/audiobooks', expect.objectContaining({
      params: { page: 1, limit: 50, series: 'Tides' },
    }))
  })
})

describe('the books of an author', () => {
  it('are asked for by the name in the address, with the series they belong to', async () => {
    server.books = [aBook({ series: 'Tides', seriesPlace: '1' })]
    renderAt('/audiobooks/authors/Ellen%2FWinther', PAGES)

    expect(await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' })).toHaveTextContent('Tides, book 1')
    expect(screen.getByRole('heading', { name: 'Ellen/Winther', level: 1 })).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/audiobooks', expect.objectContaining({
      params: { page: 1, limit: 50, author: 'Ellen/Winther', sort: 'author_asc' },
    }))
  })
})

describe('the page of a book', () => {
  const chapter = (name: string) => screen.findByRole('button', { name })

  it('goes on where the member stopped, and names the chapter of that place', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook({ listening: stoppedAt(700_000) }), { chapters: chaptersOf(3) })
    renderAt('/audiobooks/books/salt-road', PAGES)

    expect(await screen.findByRole('heading', { name: 'Salt Road', level: 1 })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Part 2/ })).toHaveAttribute('aria-current', 'true')
    expect(screen.getByRole('button', { name: /^Part 1/ })).not.toHaveAttribute('aria-current')
    await user.click(screen.getByRole('button', { name: 'Continue' }))

    expect(play).toHaveBeenCalledWith('salt-road', undefined)
  })

  it('follows the player while it plays the book, and stops it', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook({ listening: stoppedAt(700_000) }), { chapters: chaptersOf(3) })
    renderAt('/audiobooks/books/salt-road', PAGES)
    await screen.findByRole('button', { name: 'Continue' })

    act(() => {
      useSpokenStore.getState().show(openedItem('salt-road'))
      useSpokenStore.getState().observe({ isPlaying: true })
      spokenTime.update(1_300)
    })
    expect(screen.getByRole('button', { name: /^Part 3/ })).toHaveAttribute('aria-current', 'true')
    await user.click(screen.getByRole('button', { name: 'Pause' }))

    expect(spokenControls.setPlaying).toHaveBeenCalledWith(false)
    expect(play).not.toHaveBeenCalled()
  })

  it('keeps to itself while the player plays another book', async () => {
    server.opened = bookDetails(aBook({ listening: stoppedAt(700_000) }), { chapters: chaptersOf(3) })
    act(() => {
      useSpokenStore.getState().show(openedItem('low-water'))
      useSpokenStore.getState().observe({ isPlaying: true })
      spokenTime.update(1_300)
    })
    renderAt('/audiobooks/books/salt-road', PAGES)

    expect(await screen.findByRole('button', { name: 'Continue' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Part 2/ })).toHaveAttribute('aria-current', 'true')
  })

  it('plays from a chapter that the arrow keys lead to', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook(), {
      chapters: [{ title: 'Arrival', startMs: 0, endMs: HOUR }, { title: null, startMs: HOUR, endMs: 2 * HOUR }],
    })
    renderAt('/audiobooks/books/salt-road', PAGES)
    const first = await chapter('Arrival 0:00')

    first.focus()
    await user.keyboard('{ArrowDown}')
    expect(screen.getByRole('button', { name: 'Chapter 2 1:00:00' })).toHaveFocus()
    await user.keyboard('{Enter}')

    expect(play).toHaveBeenCalledWith('salt-road', 3_600)
  })

  it('draws the rows in sight of 600 chapters, and the last one when a key leads there', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook(), { chapters: chaptersOf(600) })
    renderAt('/audiobooks/books/salt-road', PAGES)
    const first = await chapter('Part 1 0:00')
    const list = within(screen.getByRole('list', { name: 'Chapters' }))

    expect(list.getAllByRole('listitem').length).toBeLessThan(30)
    expect(list.getAllByRole('listitem')[0]).toHaveAttribute('aria-setsize', '600')
    first.focus()
    await user.keyboard('{End}')

    expect(screen.getByRole('button', { name: /^Part 600/ })).toHaveFocus()
    expect(list.getAllByRole('listitem').length).toBeLessThan(30)
  })

  it('shows the book in open details, and leaves closed ones closed until they are asked for', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook())
    useContextPanelStore.setState({ isOpen: false, selectedItem: null })
    renderAt('/audiobooks/books/salt-road', PAGES)
    const details = await screen.findByRole('button', { name: 'Details' })
    expect(useContextPanelStore.getState()).toMatchObject({ isOpen: false, selectedItem: null })

    await user.click(details)
    expect(useContextPanelStore.getState()).toMatchObject({
      isOpen: true,
      activeTab: 'details',
      selectedItem: { type: 'audiobook', publicId: 'salt-road' },
    })
    cleanup()

    useContextPanelStore.setState({ isOpen: true, selectedItem: null, focusRequest: 0 })
    renderAt('/audiobooks/books/salt-road', PAGES)
    await waitFor(() => expect(useContextPanelStore.getState().selectedItem?.publicId).toBe('salt-road'))
    expect(useContextPanelStore.getState().focusRequest).toBe(0)
  })

  it('says so when the book has no chapters, and when it is gone', async () => {
    server.opened = bookDetails(aBook(), { chapters: [] })
    renderAt('/audiobooks/books/salt-road', PAGES)
    expect(await screen.findByText('This audiobook has no chapters.')).toBeInTheDocument()
    cleanup()

    server.opened = null
    renderAt('/audiobooks/books/salt-road', PAGES)
    expect(await screen.findByRole('alert')).toHaveTextContent('This audiobook is no longer in your libraries.')
  })

  it('leads back to the page before, and to all audiobooks from the first page of a visit', async () => {
    const user = userEvent.setup()
    server.opened = bookDetails(aBook())
    const { router } = renderAt('/audiobooks', PAGES)
    await user.click(await screen.findByRole('link', { name: 'Salt Road' }))
    await user.click(await screen.findByRole('button', { name: 'Back' }))
    expect(router.state.location.pathname).toBe('/audiobooks')
    cleanup()

    const visit = renderAt('/audiobooks/books/salt-road', PAGES)
    await user.click(await screen.findByRole('button', { name: 'Back' }))
    expect(visit.router.state.location.pathname).toBe('/audiobooks/books')
  })
})
