import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FakeServer } from '../../__tests__/fake-server'
import { aBook, begun, detailsOf, pageOf, READ, renderAt } from '../../__tests__/fixtures'
import type { AdministeredBook, BookFile } from '../../api/types'
import { BookDetailsPanel } from '../BookDetailsPanel'

const admin = vi.hoisted(() => ({ is: false }))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({ useIsAdmin: () => admin.is }))

const ADMINISTRATION = '/api/admin/books/lighthouse'
let server: FakeServer

const BOOK = aBook('lighthouse', { reading: begun(0.3), series: 'Kysten', seriesNumber: '1', year: 2019, publisher: 'Strandforlaget' })
const OTHER = aBook('second', { title: 'Fyrmesteren, 2. udgave' })
const file = (publicId: string, changes: Partial<BookFile> = {}): BookFile => ({
  publicId,
  path: `Ghita Nørby/${publicId}.epub`,
  size: 812_345,
  state: 'readable',
  characterCount: 412_873,
  available: true,
  ...changes,
})
const ADMINISTERED: AdministeredBook = {
  ...BOOK,
  description: null,
  corrected: [],
  files: [file('first'), file('copy', { available: false })],
}

function mount(address = '/') {
  renderAt(address, [{ path: address, element: <BookDetailsPanel bookId="lighthouse" /> }])
  return userEvent.setup()
}

beforeEach(() => {
  admin.is = false
  server = new FakeServer()
  server.on('GET', '/api/books', pageOf([BOOK, OTHER]))
  server.on('GET', ADMINISTRATION, { data: ADMINISTERED })
  server.on('GET', '/api/books/lighthouse', { data: detailsOf(BOOK, { description: 'A daughter\ngoes north.' }) })
})

afterEach(() => {
  cleanup()
  server.close()
})

describe('the details of a book', () => {
  it('say what is known of it, and nothing of its files to a member', async () => {
    mount()

    expect(await screen.findByRole('heading', { name: 'Fyrmesteren' })).toBeInTheDocument()
    expect(screen.getByText('2019 · Strandforlaget · 30 % read')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Kysten' })).toHaveAttribute('href', '/reading/books/series/Kysten')
    expect(screen.queryByRole('button', { name: 'Correct details' })).toBeNull()
    expect(server.asked.map(({ path }) => path)).toEqual(['/api/books/lighthouse'])
  })

  it('have a paragraph for each of the description', async () => {
    mount()
    const first = await screen.findByText('A daughter')

    expect(first.tagName).toBe('P')
    expect(first.nextElementSibling).toHaveTextContent('goes north.')
  })

  it('open the book and hold the favorite, except beside the page of the book, which has both', async () => {
    mount()
    expect(await screen.findByRole('link', { name: 'Continue' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Favorite' })).toHaveAttribute('aria-pressed', 'false')
    cleanup()

    mount('/reading/books/lighthouse')
    expect(await screen.findByRole('button', { name: 'Mark as read' })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Continue' })).toBeNull()
    expect(screen.queryByRole('button', { name: /avorite/ })).toBeNull()
  })

  it('call what forgets the place of a begun book by its name', async () => {
    server.on('PUT', '/api/books/lighthouse/read', { data: { ...BOOK.reading, progress: null, place: null } })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Mark as not started' }))

    expect(server.requests('PUT', '/api/books/lighthouse/read')).toMatchObject([{ body: { read: false } }])
  })

  it('show a book as read as soon as the server has taken the mark', async () => {
    server.on('PUT', '/api/books/lighthouse/read', { data: { ...READ, place: null } })
    const user = mount()
    const mark = await screen.findByRole('button', { name: 'Mark as read' })
    server.on('GET', '/api/books/lighthouse', () => new Promise(() => undefined))
    await user.click(mark)

    expect(await screen.findByText('Read')).toBeInTheDocument()
    expect(server.requests('PUT', '/api/books/lighthouse/read')).toMatchObject([{ body: { read: true } }])
    expect(screen.getByRole('link', { name: 'Read again' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Mark as read' })).toBeNull()
  })

  it('go on with a book that is read a second time, and can end that both ways', async () => {
    server.on('GET', '/api/books/lighthouse', { data: detailsOf({ ...BOOK, reading: { ...READ, progress: 0.12 } }) })
    mount()

    expect(await screen.findByRole('link', { name: 'Continue' })).toBeInTheDocument()
    expect(screen.getByText('2019 · Strandforlaget · 12 % read')).toBeInTheDocument()
    expect(screen.queryByText('Read')).toBeNull()
    expect(screen.getByRole('button', { name: 'Mark as read' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Mark as unread' })).toBeInTheDocument()
  })
})

describe('what an administrator changes', () => {
  beforeEach(() => { admin.is = true })

  it('sends the corrected fields alone', async () => {
    server.on('PATCH', ADMINISTRATION, { data: ADMINISTERED })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Correct details' }))
    const number = screen.getByRole('textbox', { name: 'Number' })
    await user.clear(number)
    await user.type(number, '1.5')
    await user.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(server.requests('PATCH', ADMINISTRATION)).toMatchObject([{ body: { seriesNumber: '1.5' } }]))
  })

  it('tells the files apart and separates one', async () => {
    server.on('POST', `${ADMINISTRATION}/separate`, { data: ADMINISTERED })
    const user = mount()
    const files = await screen.findByRole('list', { name: 'Files' })
    expect(await within(files).findByText(/412,873 characters$/)).toBeInTheDocument()
    expect(within(files).getByText(/Not available$/)).toBeInTheDocument()
    await user.click(within(files).getByRole('button', { name: 'Separate file Ghita Nørby/copy.epub' }))
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Separate file' }))

    await waitFor(() => expect(server.requests('POST', /./)).toMatchObject([
      { path: `${ADMINISTRATION}/separate`, body: { file: 'copy' } },
    ]))
  })

  it('joins another book after a second look at what goes', async () => {
    server.on('POST', `${ADMINISTRATION}/join`, { data: ADMINISTERED })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Join with another book' }))
    await user.click(await screen.findByRole('radio', { name: /2\. udgave/ }))
    await user.click(screen.getByRole('button', { name: 'Next' }))
    expect(server.requests('POST', /./)).toEqual([])
    expect(screen.getByRole('group', { name: 'The book that stays' })).toHaveTextContent('Fyrmesteren')
    await user.click(screen.getByRole('button', { name: 'Join books' }))

    await waitFor(() => expect(server.requests('POST', /./)).toMatchObject([
      { path: `${ADMINISTRATION}/join`, body: { book: 'second' } },
    ]))
  })
})
