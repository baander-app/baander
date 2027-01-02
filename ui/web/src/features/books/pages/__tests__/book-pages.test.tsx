import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { anIssueOf, begun as begunIssue } from '@/features/reading/__tests__/fixtures'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { ReadingMarksPage } from '@/features/reading/pages/ReadingMarksPage'
import { FakeServer, Refusal } from '../../__tests__/fake-server'
import { aBook, aBookmark, begun, detailsOf, pageOf, READ, renderAt } from '../../__tests__/fixtures'
import type { Book, BookGroup } from '../../api/types'
import { BookDetailPage } from '../BookDetailPage'
import { BookShelvesPage } from '../BookShelvesPage'
import { BookAuthorPage, BooksOfSeriesPage } from '../BooksOfGroupPage'

const admin = vi.hoisted(() => ({ is: false }))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({ useIsAdmin: () => admin.is }))

const LIGHTHOUSE = aBook('lighthouse', { reading: begun(0.3899), series: 'Kysten', seriesNumber: '1' })
const HARBOUR = aBook('harbour', { title: 'Havnen', reading: READ, series: 'Kysten', seriesNumber: '2.5' })
const FLOOD = aBook('flood', { title: 'Stormfloden', authors: ['Dirch Passer'], state: 'protected' })

const group = (name: string, bookCount: number): BookGroup => ({ name, bookCount, coverUrl: null, authors: [] })
const library = (type: string) => ({ publicId: type, name: type, slug: type, type, sortOrder: 1 })

let server: FakeServer

const asked = (path: string) => server.requests('GET', path).map(({ query }) => query)

beforeEach(() => {
  admin.is = false
  server = new FakeServer()
  server.on('GET', '/api/books', pageOf([LIGHTHOUSE, HARBOUR, FLOOD]))
  server.on('GET', '/api/books/authors', pageOf([group('Dirch Passer', 1), group('Ghita Nørby', 2)]))
  server.on('GET', '/api/books/series', pageOf([]))
  server.on('GET', '/api/user/continue-reading/books', pageOf([LIGHTHOUSE]))
  server.on('GET', '/api/user/continue-reading', pageOf([]))
  server.on('GET', '/api/reading/publications', pageOf([]))
  server.on('GET', '/api/libraries', { data: [library('book')] })
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  server.close()
  useSelectionStore.setState(useSelectionStore.getInitialState())
})

describe('the page of all books', () => {
  const mount = (search = '') => renderAt(`/reading/books${search}`, [
    { path: '/reading/books', element: <BookShelvesPage /> },
    { path: '/reading/books/:bookId', element: <p>One book</p> },
  ])

  it('has a shelf for what there is, and none for series without any', async () => {
    mount()
    await screen.findByRole('region', { name: 'Authors' })
    await screen.findByRole('region', { name: 'Continue reading' })

    expect(screen.queryByRole('region', { name: 'Series' })).toBeNull()
    const titles = screen.getByRole('region', { name: 'All titles' })
    await within(titles).findByRole('article', { name: 'Havnen by Ghita Nørby' })
    expect(within(titles).getAllByRole('article').map(card => card.textContent)).toEqual([
      'FyrmesterenGhita Nørby38\u00a0% read',
      'HavnenGhita NørbyRead',
      'StormflodenDirch PasserProtected against copying',
    ])
  })

  it('previews a book at a press, and opens its page with Enter', async () => {
    mount()
    const cover = await screen.findByRole('button', { name: 'Preview Havnen by Ghita Nørby' })
    fireEvent.click(cover)
    expect(useSelectionStore.getState()).toMatchObject({ selectedType: 'book', selectedId: 'harbour' })

    fireEvent.keyDown(cover, { key: 'Enter' })
    expect(await screen.findByText('One book')).toBeInTheDocument()
  })

  it('asks for another order and for the favorites, and begins at the first page', async () => {
    const user = userEvent.setup()
    const { router } = mount('?page=2')
    server.on('GET', '/api/books', pageOf([LIGHTHOUSE], { current_page: 2, last_page: 3 }))
    await user.click(await screen.findByRole('button', { name: 'Title' }))
    await user.click(await screen.findByRole('menuitemradio', { name: 'Recently added' }))
    await user.click(screen.getByRole('button', { name: 'Favorites' }))

    expect(router.state.location.search).toBe('?sort=added_desc&loved=true')
    await waitFor(() => expect(asked('/api/books').at(-1)).toEqual({ page: '1', limit: '50', sort: 'added_desc', loved: 'true' }))
    expect(screen.queryByRole('region', { name: 'Authors' })).toBeNull()
  })

  it('says that no book has the words', async () => {
    server.on('GET', '/api/books', pageOf([]))
    mount('?q=dune')

    expect(await screen.findByText(/^No book has these words/)).toBeInTheDocument()
    expect(asked('/api/books')).toEqual([{ page: '1', limit: '50', sort: 'title_asc', q: 'dune' }])
  })
})

describe('the books of an author and of a series', () => {
  it('leaves the order to the server and shows where a book belongs', async () => {
    server.on('GET', '/api/books', pageOf([LIGHTHOUSE, HARBOUR]))
    renderAt('/reading/books/series/Kysten', [{ path: '/reading/books/series/:name', element: <BooksOfSeriesPage /> }])

    const card = await screen.findByRole('article', { name: 'Havnen by Ghita Nørby' })
    expect(card).toHaveTextContent('Book 2.5')
    expect(asked('/api/books')).toEqual([{ page: '1', limit: '50', series: 'Kysten' }])
    expect(screen.getByRole('link', { name: 'Ghita Nørby' })).toHaveAttribute('href', '/reading/books/authors/Ghita%20N%C3%B8rby')
  })

  it('names the series of each book of an author', async () => {
    server.on('GET', '/api/books', pageOf([HARBOUR]))
    renderAt('/reading/books/authors/Ghita%20N%C3%B8rby', [{ path: '/reading/books/authors/:name', element: <BookAuthorPage /> }])

    expect(await screen.findByRole('article', { name: 'Havnen by Ghita Nørby' })).toHaveTextContent('Kysten, book 2.5')
    expect(asked('/api/books')).toEqual([{ page: '1', limit: '50', author: 'Ghita Nørby' }])
  })
})

describe('the page of a book', () => {
  const mount = (book: Book, changes = {}) => {
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(600)
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(40)
    server.on('GET', `/api/books/${book.publicId}`, { data: detailsOf(book, changes) })

    return renderAt(`/reading/books/${book.publicId}`, [
      { path: '/reading/books/:bookId', element: <BookDetailPage /> },
      { path: '/reading/books/:bookId/read', element: <p>The reader</p> },
    ])
  }

  it('goes on with the book, and opens a chapter at its place', async () => {
    const { router } = mount(LIGHTHOUSE, { reading: { ...begun(0.4), place: { section: 3, character: 20 } } })
    expect(await screen.findByRole('link', { name: 'Continue' })).toHaveAttribute('href', '/reading/books/lighthouse/read')
    const chapter = await screen.findByRole('button', { name: /^The Harbour/ })
    expect(chapter).toHaveAttribute('aria-current', 'location')
    expect(screen.getByText('Part two').closest('button')).toBeNull()

    fireEvent.click(chapter)
    expect(router.state.location.pathname + router.state.location.search).toBe('/reading/books/lighthouse/read?section=3&character=0')
  })

  it('offers no reading of a protected book, and says why', async () => {
    mount(FLOOD, { sections: [], chapters: [] })

    expect(await screen.findByText('Protected against copying')).toBeInTheDocument()
    expect(screen.getByText('This book cannot be opened.')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: /reading$/ })).toBeNull()
  })

  it.each([
    [false, 'An administrator can replace the file.'],
    [true, 'Replace the file in the library and scan again.'],
  ])('says what can be done about a damaged file, to an administrator: %s', async (isAdmin, advice) => {
    admin.is = isAdmin
    mount({ ...LIGHTHOUSE, state: 'damaged' }, { sections: [], chapters: [] })

    expect(await screen.findByText(`This book cannot be opened. ${advice}`)).toBeInTheDocument()
  })

  it('says where chapters begin, and nothing of what stands before the text', async () => {
    mount(LIGHTHOUSE, {
      chapters: [
        { title: 'Cover', depth: 0, place: { section: 1, character: 0 } },
        { title: 'The Road North', depth: 0, place: { section: 2, character: 0 } },
        { title: 'The Harbour', depth: 0, place: { section: 3, character: 0 } },
      ],
    })

    expect(await screen.findByText('Begins at')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Cover/ })).toHaveAccessibleName('Cover')
    expect(screen.getByRole('button', { name: /^The Harbour/ })).toHaveAccessibleName(/begins at 33\s%$/)
  })

  it('says that the book is gone', async () => {
    renderAt('/reading/books/away', [{ path: '/reading/books/:bookId', element: <BookDetailPage /> }])

    expect(await screen.findByRole('alert')).toHaveTextContent('This book is no longer in your libraries.')
  })

  it('changes the favorite', async () => {
    server.on('PUT', '/api/user/books/loved/lighthouse', { data: { bookPublicId: 'lighthouse', favorited: true } })
    mount(LIGHTHOUSE)
    fireEvent.click(await screen.findByRole('button', { name: 'Favorite' }))

    await waitFor(() => expect(server.requests('PUT', '/api/user/books/loved/lighthouse')).toHaveLength(1))
  })
})

describe('books among the other things to read', () => {
  it('stand under Continue reading in the order of the last reading', async () => {
    server.on('GET', '/api/libraries', { data: [library('book'), library('publication')] })
    server.on('GET', '/api/user/continue-reading', pageOf([
      anIssueOf('2026-12-17', { reading: { ...begunIssue(4), updatedAt: '2026-12-22T10:00:00Z' } }),
    ]))
    server.on('GET', '/api/user/continue-reading/books', pageOf([
      { ...LIGHTHOUSE, reading: { ...begun(0.2), updatedAt: '2026-12-23T10:00:00Z' } },
      { ...HARBOUR, reading: { ...begun(0.6), updatedAt: '2026-12-21T10:00:00Z' } },
    ]))
    renderAt('/reading', [{ path: '/reading', element: <ReadingHomePage /> }])
    const shelf = screen.getByRole('region', { name: 'Continue reading' })
    await within(shelf).findByText('Havnen')

    expect(within(shelf).getAllByRole('article').map(card => card.textContent)).toEqual([
      expect.stringContaining('Fyrmesteren'),
      expect.stringContaining('Harbour Weekly'),
      expect.stringContaining('Havnen'),
    ])
  })

  it('stand under Continue reading with their share, also when they are read a second time', async () => {
    server.on('GET', '/api/user/continue-reading/books', pageOf([{ ...LIGHTHOUSE, reading: { ...READ, progress: 0.12 } }]))
    renderAt('/reading/books', [{ path: '/reading/books', element: <BookShelvesPage /> }])
    const shelf = await screen.findByRole('region', { name: 'Continue reading' })

    expect(await within(shelf).findByText('12 % read')).toBeInTheDocument()
    expect(within(shelf).queryByText('Read')).toBeNull()
  })

  it('are not searched for words that stand everywhere, and the server says so once', async () => {
    server.on('GET', '/api/books/search', new Refusal(422, 'These words stand in too many places. Add a rarer one.', 'words_too_common'))
    renderAt('/reading?q=the', [{ path: '/reading', element: <ReadingHomePage /> }])

    expect(await screen.findByText('These words stand in too many places. Add a rarer one.')).toBeInTheDocument()
    expect(asked('/api/books/search')).toEqual([{ q: 'the', page: '1', limit: '20' }])
    expect(screen.queryByRole('button', { name: 'Retry' })).toBeNull()
  })

  it('are not asked for by a member who has none', async () => {
    server.on('GET', '/api/libraries', { data: [library('publication')] })
    renderAt('/reading', [{ path: '/reading', element: <ReadingHomePage /> }])
    await screen.findByText(/^No magazines/)

    expect(server.requests('GET', /\/books/)).toEqual([])
  })

  it('have the list of their marks beside that of the issues', async () => {
    server.on('GET', '/api/libraries', { data: [library('book'), library('publication')] })
    server.on('GET', '/api/user/book-marks', pageOf([{ ...aBookmark(2, 40, { note: 'Ask Ove', progress: 0.38 }), book: LIGHTHOUSE }]))
    const user = userEvent.setup()
    const { router } = renderAt('/reading/bookmarks', [{ path: '/reading/bookmarks', element: <ReadingMarksPage /> }])
    await user.click(await screen.findByRole('tab', { name: 'Books' }))

    const mark = await screen.findByRole('link', { name: /Ask Ove/ })
    expect(mark).toHaveTextContent('The Road North, 38 %')
    expect(mark).toHaveAttribute('href', '/reading/books/lighthouse/read?section=2&character=40')
    expect(router.state.location.search).toBe('?in=books')
  })

  it('name a bookmark without a note by the words that stand there', async () => {
    const words = 'The boats lay close together…'
    server.on('GET', '/api/libraries', { data: [library('book')] })
    server.on('GET', '/api/user/book-marks', pageOf([
      { ...aBookmark(2, 40, { words }), book: LIGHTHOUSE },
      { ...aBookmark(3, 7, { words: 'Nobody saw it…', note: 'Ask Ove' }), book: LIGHTHOUSE },
    ]))
    renderAt('/reading/bookmarks?in=books', [{ path: '/reading/bookmarks', element: <ReadingMarksPage /> }])

    expect(await screen.findByRole('link', { name: new RegExp(words) })).toHaveAttribute('href', '/reading/books/lighthouse/read?section=2&character=40')
    expect(screen.getByRole('link', { name: /Ask Ove/ })).not.toHaveTextContent('Nobody saw it')
  })
})
