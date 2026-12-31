import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { aBook, begun, detailsOf, pageOf, READ, renderAt } from '../../__tests__/fixtures'
import type { AdministeredBook, BookFile } from '../../api/types'
import { BookDetailsPanel } from '../BookDetailsPanel'

const admin = vi.hoisted(() => ({ is: false }))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({ useIsAdmin: () => admin.is }))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const patch = vi.mocked(AXIOS_INSTANCE.patch)
const post = vi.mocked(AXIOS_INSTANCE.post)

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

function mount() {
  renderAt('/', [{ path: '/', element: <BookDetailsPanel bookId="lighthouse" /> }])
  return userEvent.setup()
}

beforeEach(() => {
  admin.is = false
  get.mockImplementation(async url => ({
    data: url === '/api/books'
      ? pageOf([BOOK, OTHER])
      : { data: url.startsWith('/api/admin/') ? ADMINISTERED : detailsOf(BOOK, { description: 'A daughter\ngoes north.' }) },
  }))
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('the details of a book', () => {
  it('say what is known of it, and nothing of its files to a member', async () => {
    mount()

    expect(await screen.findByRole('heading', { name: 'Fyrmesteren' })).toBeInTheDocument()
    expect(screen.getByText('2019 · Strandforlaget · 30 % read')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Kysten' })).toHaveAttribute('href', '/reading/books/series/Kysten')
    expect(screen.queryByRole('button', { name: 'Correct details' })).toBeNull()
    expect(get.mock.calls.map(([url]) => url)).toEqual(['/api/books/lighthouse'])
  })

  it('show a book as read as soon as the server has taken the mark', async () => {
    put.mockResolvedValue({ data: { data: { ...READ, place: null } } })
    const user = mount()
    get.mockImplementation(() => new Promise(() => undefined))
    await user.click(await screen.findByRole('button', { name: 'Mark as read' }))

    expect(put).toHaveBeenCalledWith('/api/books/lighthouse/read', { read: true })
    expect(await screen.findByText('Read')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Start reading' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Mark as read' })).toBeNull()
  })
})

describe('what an administrator changes', () => {
  beforeEach(() => { admin.is = true })

  it('sends the corrected fields alone', async () => {
    patch.mockResolvedValue({ data: null })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Correct details' }))
    const number = screen.getByRole('textbox', { name: 'Number' })
    await user.clear(number)
    await user.type(number, '1.5')
    await user.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(patch).toHaveBeenCalledExactlyOnceWith('/api/admin/books/lighthouse', { seriesNumber: '1.5' }))
  })

  it('tells the files apart and separates one', async () => {
    post.mockResolvedValue({ data: null })
    const user = mount()
    const files = await screen.findByRole('list', { name: 'Files' })
    expect(await within(files).findByText(/412,873 characters$/)).toBeInTheDocument()
    expect(within(files).getByText(/Not available$/)).toBeInTheDocument()
    await user.click(within(files).getByRole('button', { name: 'Separate file Ghita Nørby/copy.epub' }))
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Separate file' }))

    await waitFor(() => expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/books/lighthouse/separate', { file: 'copy' }))
  })

  it('joins another book after a second look at what goes', async () => {
    post.mockResolvedValue({ data: null })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Join with another book' }))
    await user.click(await screen.findByRole('radio', { name: /2\. udgave/ }))
    await user.click(screen.getByRole('button', { name: 'Next' }))
    expect(post).not.toHaveBeenCalled()
    expect(screen.getByRole('group', { name: 'The book that stays' })).toHaveTextContent('Fyrmesteren')
    await user.click(screen.getByRole('button', { name: 'Join books' }))

    await waitFor(() => expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/books/lighthouse/join', { book: 'second' }))
  })
})
