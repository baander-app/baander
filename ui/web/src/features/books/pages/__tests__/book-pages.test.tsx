import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { anIssueOf, begun as begunIssue } from '@/features/reading/__tests__/fixtures'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { ReadingMarksPage } from '@/features/reading/pages/ReadingMarksPage'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { aBook, aBookmark, begun, detailsOf, pageOf, READ, refusedWith, renderAt } from '../../__tests__/fixtures'
import type { Book, BookGroup } from '../../api/types'
import { BookDetailPage } from '../BookDetailPage'
import { BookShelvesPage } from '../BookShelvesPage'
import { BookAuthorPage, BooksOfSeriesPage } from '../BooksOfGroupPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)

const LIGHTHOUSE = aBook('lighthouse', { reading: begun(0.3899), series: 'Kysten', seriesNumber: '1' })
const HARBOUR = aBook('harbour', { title: 'Havnen', reading: READ, series: 'Kysten', seriesNumber: '2.5' })
const FLOOD = aBook('flood', { title: 'Stormfloden', authors: ['Dirch Passer'], state: 'protected' })

const group = (name: string, bookCount: number): BookGroup => ({ name, bookCount, coverUrl: null, authors: [] })
const library = (type: string) => ({ publicId: type, name: type, slug: type, type, sortOrder: 1 })

/** What the server answers, by the path of the request. */
let answers: Record<string, unknown>

const asked = (path: string) => get.mock.calls.filter(([url]) => url === path).map(([, config]) => config?.params as unknown)

beforeEach(() => {
  answers = {
    '/api/books': pageOf([LIGHTHOUSE, HARBOUR, FLOOD]),
    '/api/books/authors': pageOf([group('Dirch Passer', 1), group('Ghita Nørby', 2)]),
    '/api/books/series': pageOf([]),
    '/api/user/continue-reading/books': pageOf([LIGHTHOUSE]),
    '/api/user/continue-reading': pageOf([]),
    '/api/reading/publications': pageOf([]),
    '/api/libraries': { data: [library('book')] },
  }
  get.mockImplementation(async url => {
    if (!(url in answers)) throw refusedWith(404, 'Not found')

    return { data: answers[url] }
  })
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  vi.clearAllMocks()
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
    await screen.findByRole('region', { name: 'Continue Reading' })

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
    answers['/api/books'] = pageOf([LIGHTHOUSE], { current_page: 2, last_page: 3 })
    await user.click(await screen.findByRole('button', { name: 'Title' }))
    await user.click(await screen.findByRole('menuitemradio', { name: 'Recently added' }))
    await user.click(screen.getByRole('button', { name: 'Favorites' }))

    expect(router.state.location.search).toBe('?sort=added_desc&loved=true')
    await waitFor(() => expect(asked('/api/books').at(-1)).toEqual({ page: 1, limit: 50, sort: 'added_desc', loved: true }))
    expect(screen.queryByRole('region', { name: 'Authors' })).toBeNull()
  })

  it('says that no book has the words', async () => {
    answers['/api/books'] = pageOf([])
    mount('?q=dune')

    expect(await screen.findByText(/^No book has these words/)).toBeInTheDocument()
    expect(asked('/api/books')).toEqual([{ page: 1, limit: 50, sort: 'title_asc', q: 'dune' }])
  })
})

describe('the books of an author and of a series', () => {
  it('leaves the order to the server and shows where a book belongs', async () => {
    answers['/api/books'] = pageOf([LIGHTHOUSE, HARBOUR])
    renderAt('/reading/books/series/Kysten', [{ path: '/reading/books/series/:name', element: <BooksOfSeriesPage /> }])

    const card = await screen.findByRole('article', { name: 'Havnen by Ghita Nørby' })
    expect(card).toHaveTextContent('Book 2.5')
    expect(asked('/api/books')).toEqual([{ page: 1, limit: 50, series: 'Kysten' }])
    expect(screen.getByRole('link', { name: 'Ghita Nørby' })).toHaveAttribute('href', '/reading/books/authors/Ghita%20N%C3%B8rby')
  })

  it('names the series of each book of an author', async () => {
    answers['/api/books'] = pageOf([HARBOUR])
    renderAt('/reading/books/authors/Ghita%20N%C3%B8rby', [{ path: '/reading/books/authors/:name', element: <BookAuthorPage /> }])

    expect(await screen.findByRole('article', { name: 'Havnen by Ghita Nørby' })).toHaveTextContent('Kysten, book 2.5')
    expect(asked('/api/books')).toEqual([{ page: 1, limit: 50, author: 'Ghita Nørby' }])
  })
})

describe('the page of a book', () => {
  const mount = (book: Book, changes = {}) => {
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(600)
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(40)
    answers[`/api/books/${book.publicId}`] = { data: detailsOf(book, changes) }

    return renderAt(`/reading/books/${book.publicId}`, [
      { path: '/reading/books/:bookId', element: <BookDetailPage /> },
      { path: '/reading/books/:bookId/read', element: <p>The reader</p> },
    ])
  }

  it('goes on with the book, and opens a chapter at its place', async () => {
    const { router } = mount(LIGHTHOUSE, { reading: { ...begun(0.4), place: { section: 3, character: 20 } } })
    expect(await screen.findByRole('link', { name: 'Continue reading' })).toHaveAttribute('href', '/reading/books/lighthouse/read')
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

  it('says that the book is gone', async () => {
    renderAt('/reading/books/away', [{ path: '/reading/books/:bookId', element: <BookDetailPage /> }])

    expect(await screen.findByRole('alert')).toHaveTextContent('This book is no longer in your libraries.')
  })

  it('changes the favorite', async () => {
    put.mockResolvedValue({ data: { data: { bookPublicId: 'lighthouse', favorited: true } } })
    mount(LIGHTHOUSE)
    fireEvent.click(await screen.findByRole('button', { name: 'Favorite' }))

    await waitFor(() => expect(put).toHaveBeenCalledWith('/api/user/books/loved/lighthouse'))
  })
})

describe('books among the other things to read', () => {
  it('stand under Continue Reading in the order of the last reading', async () => {
    answers['/api/libraries'] = { data: [library('book'), library('publication')] }
    answers['/api/user/continue-reading'] = pageOf([
      anIssueOf('2026-12-17', { reading: { ...begunIssue(4), updatedAt: '2026-12-22T10:00:00Z' } }),
    ])
    answers['/api/user/continue-reading/books'] = pageOf([
      { ...LIGHTHOUSE, reading: { ...begun(0.2), updatedAt: '2026-12-23T10:00:00Z' } },
      { ...HARBOUR, reading: { ...begun(0.6), updatedAt: '2026-12-21T10:00:00Z' } },
    ])
    renderAt('/reading', [{ path: '/reading', element: <ReadingHomePage /> }])
    const shelf = screen.getByRole('region', { name: 'Continue Reading' })
    await within(shelf).findByText('Havnen')

    expect(within(shelf).getAllByRole('article').map(card => card.textContent)).toEqual([
      expect.stringContaining('Fyrmesteren'),
      expect.stringContaining('Harbour Weekly'),
      expect.stringContaining('Havnen'),
    ])
  })

  it('are not asked for by a member who has none', async () => {
    answers['/api/libraries'] = { data: [library('publication')] }
    renderAt('/reading', [{ path: '/reading', element: <ReadingHomePage /> }])
    await screen.findByText(/^No magazines/)

    expect(get.mock.calls.map(([url]) => url).filter(url => url.includes('/books'))).toEqual([])
  })

  it('have the list of their marks beside that of the issues', async () => {
    answers['/api/libraries'] = { data: [library('book'), library('publication')] }
    answers['/api/user/book-marks'] = pageOf([{ ...aBookmark(2, 40, { note: 'Ask Ove', progress: 0.38 }), book: LIGHTHOUSE }])
    const user = userEvent.setup()
    const { router } = renderAt('/reading/bookmarks', [{ path: '/reading/bookmarks', element: <ReadingMarksPage /> }])
    await user.click(await screen.findByRole('tab', { name: 'Books' }))

    const mark = await screen.findByRole('link', { name: /Ask Ove/ })
    expect(mark).toHaveTextContent('The Road North, 38 %')
    expect(mark).toHaveAttribute('href', '/reading/books/lighthouse/read?section=2&character=40')
    expect(router.state.location.search).toBe('?in=books')
  })
})
