import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import { aBook, administered, aFile, bookDetails, HOUR, stoppedAt } from '../../__tests__/fixtures'
import type { AdministeredAudiobook, Audiobook, AudiobookDetail } from '../../api/types'
import { BooksPage } from '../../pages/BooksPage'
import { BookDetailsPanel } from '../BookDetailsPanel'
import { BookCorrectionProvider } from '../corrections/BookCorrectionProvider'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)
const post = vi.mocked(AXIOS_INSTANCE.post)
const initialAuth = useAuthStore.getState()

const server: { books: Audiobook[]; opened: AudiobookDetail; files: AdministeredAudiobook } = {
  books: [],
  opened: bookDetails(aBook()),
  files: administered(aBook()),
}

async function answer(url: string) {
  if (url === '/api/audiobooks') return pageOf(server.books)
  if (url === '/api/admin/audiobooks/salt-road') return { data: server.files }
  return { data: server.opened }
}

const PAGES = [{
  path: '/audiobooks/books',
  element: (
    <BookCorrectionProvider>
      <main><BooksPage /></main>
      <aside aria-label="Details"><BookDetailsPanel bookId="salt-road" /></aside>
    </BookCorrectionProvider>
  ),
}]

function signIn(...roles: string[]) {
  useAuthStore.setState({ user: { publicId: 'reader', roles } as unknown as typeof initialAuth.user })
}

async function renderPanel() {
  const user = userEvent.setup()
  renderAt('/audiobooks/books', PAGES)
  const panel = within(screen.getByRole('complementary', { name: 'Details' }))
  await panel.findByRole('heading', { name: 'Salt Road' })

  return { user, panel }
}

/** Opens a correction from the details with the keyboard alone. */
async function openCorrection(name: string) {
  const { user, panel } = await renderPanel()
  const opener = panel.getByRole('button', { name })
  opener.focus()
  await user.keyboard('{Enter}')

  return { user, opener, dialog: within(await screen.findByRole('dialog', { name })) }
}

beforeEach(() => {
  const book = aBook()
  Object.assign(server, {
    books: [book, aBook({ publicId: 'second-half', title: 'Salt Road, second half', durationMs: 5 * HOUR })],
    opened: bookDetails(book),
    files: administered(book),
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(480)
  signIn('ROLE_USER', 'ROLE_ADMIN')
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  vi.resetAllMocks()
  useAuthStore.setState(initialAuth, true)
})

describe('the details of a book', () => {
  it('say who wrote and read it, where it belongs, and how far the member is', async () => {
    server.opened = bookDetails(aBook({
      subtitle: 'A novel',
      series: 'Tides',
      seriesPlace: '2.5',
      listening: stoppedAt(9 * HOUR),
    }), { publisher: 'Harbour House', description: 'The road runs under the sea.' })
    const { panel } = await renderPanel()

    expect(panel.getByRole('link', { name: 'Bodil Kjer' })).toHaveAttribute('href', '/audiobooks/authors/Bodil%20Kjer')
    expect(panel.getByText('Dirch Passer').closest('p')).toHaveTextContent('Read by Dirch Passer')
    expect(panel.getByRole('link', { name: 'Tides' }).closest('p')).toHaveTextContent('Book 2.5 of Tides')
    expect(panel.getByText('9 h 42 min · 2004 · Harbour House · 42 min left')).toBeInTheDocument()
    expect(panel.getByText('The road runs under the sea.')).toBeInTheDocument()
    expect(panel.getByRole('button', { name: 'Continue' })).toBeInTheDocument()
  })

  it('show an administrator the files, and what is wrong with one', async () => {
    server.files = administered(aBook(), {
      files: [aFile(1), aFile(2, { condition: 'damaged', position: null, durationMs: 0 }), aFile(3, { available: false, position: null })],
    })
    const { panel } = await renderPanel()

    const files = within(await panel.findByRole('list', { name: 'Files' }))
    expect(panel.getByRole('heading', { name: '3 files' })).toBeInTheDocument()
    expect(files.getAllByRole('listitem').map(file => file.textContent)).toEqual([
      '01.mp31 h · 50.0 MB · Bodil Kjer/Salt Road',
      '02.mp3Damaged · 50.0 MB · Bodil Kjer/Salt Road',
      '03.mp3Not available · 50.0 MB · Bodil Kjer/Salt Road',
    ])
  })

  it('show a member neither files nor corrections, and ask for none', async () => {
    signIn('ROLE_USER')
    const { user, panel } = await renderPanel()

    expect(panel.queryByRole('button', { name: 'Correct details' })).toBeNull()
    expect(get).not.toHaveBeenCalledWith('/api/admin/audiobooks/salt-road', expect.anything())
    await user.pointer({ keys: '[MouseRight]', target: await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' }) })
    expect((await screen.findAllByRole('menuitem')).map(item => item.textContent)).toEqual(['Play', 'Open', 'Mark as finished'])
  })
})

describe('correcting a book', () => {
  it('sends the fields that changed, and gives the focus back', async () => {
    const { user, opener, dialog } = await openCorrection('Correct details')
    patch.mockResolvedValue({ data: null })
    const authors = await dialog.findByRole('textbox', { name: 'Authors' })
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()

    await user.type(authors, '{Enter}Preben Neergaard')
    await user.type(dialog.getByRole('textbox', { name: 'Series' }), 'Tides')
    await user.type(dialog.getByRole('textbox', { name: 'Place' }), '2.5{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/audiobooks/salt-road', {
      authors: ['Bodil Kjer', 'Preben Neergaard'],
      series: 'Tides',
      seriesPlace: '2.5',
    })
  })

  it('explains beside the field what it cannot send', async () => {
    const { user, dialog } = await openCorrection('Correct details')
    const year = await dialog.findByRole('textbox', { name: 'Year' })

    await user.clear(year)
    await user.type(year, '98')

    expect(year).toHaveAccessibleDescription('Write the year in four digits.')
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()
  })

  it('puts the focus on the heading of the page when the card that opened it is gone', async () => {
    const { user } = await renderPanel()
    patch.mockImplementation(async () => {
      server.books = []
      return { data: null }
    })
    await user.pointer({ keys: '[MouseRight]', target: await screen.findByRole('article', { name: 'Salt Road by Bodil Kjer' }) })
    await user.click(await screen.findByRole('menuitem', { name: 'Correct details' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Correct details' }))

    await user.type(await dialog.findByRole('textbox', { name: 'Title' }), ' of the North{Enter}')

    await waitFor(() => expect(screen.getByRole('heading', { name: 'All audiobooks' })).toHaveFocus())
  })
})

describe('the cover of a book', () => {
  it('is sent as the picture that was chosen', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:cover')
    URL.revokeObjectURL = vi.fn()
    const { user, dialog } = await openCorrection('Choose cover')
    post.mockResolvedValue({ data: null })
    const picture = new File(['picture'], 'cover.png', { type: 'image/png' })

    await user.upload(dialog.getByLabelText('Picture'), picture)
    await user.click(dialog.getByRole('button', { name: 'Save cover' }))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/admin/audiobooks/salt-road/cover', expect.any(FormData)))
    expect((post.mock.calls[0][1] as FormData).get('cover')).toEqual(picture)
    await waitFor(() => expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:cover'))
  })
})

describe('joining two books', () => {
  it('names the book that stays, and joins them after a second question, by keyboard', async () => {
    const { user, opener, dialog } = await openCorrection('Join with another book')
    post.mockResolvedValue({ data: null })
    const other = await dialog.findByRole('radio', { name: /^Salt Road, second half/ })
    expect(dialog.getAllByRole('radio')).toHaveLength(1)
    expect(get).toHaveBeenLastCalledWith('/api/audiobooks', expect.objectContaining({
      params: { page: 1, limit: 20, library: 'shelf' },
    }))

    await user.tab()
    expect(other).toHaveFocus()
    await user.keyboard(' {Enter}')

    const staying = within(dialog.getByRole('group', { name: 'The book that stays' }))
    expect(staying.getByText('Salt Road')).toBeInTheDocument()
    expect(dialog.getByText(/“Salt Road, second half” then leaves the list/)).toBeInTheDocument()
    expect(dialog.getByRole('button', { name: 'Back' })).toHaveFocus()
    expect(post).not.toHaveBeenCalled()
    await user.tab()
    await user.keyboard('{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(post).toHaveBeenCalledWith('/api/admin/audiobooks/salt-road/join', { audiobook: 'second-half' })
  })

  it('shows a refusal in the dialog, from which the member can go back to the choice', async () => {
    const { user, dialog } = await openCorrection('Join with another book')
    post.mockRejectedValue(refusedWith(422, 'A book stays in its library.'))
    await user.click(await dialog.findByRole('radio', { name: /^Salt Road, second half/ }))
    await user.click(dialog.getByRole('button', { name: 'Next' }))
    await user.click(dialog.getByRole('button', { name: 'Join books' }))

    expect(await dialog.findByRole('alert')).toHaveTextContent('A book stays in its library.')
    await user.click(dialog.getByRole('button', { name: 'Back' }))

    expect(dialog.queryByRole('alert')).toBeNull()
    expect(dialog.getByRole('radio', { name: /^Salt Road, second half/ })).toBeChecked()
  })
})

describe('splitting a book', () => {
  it('makes the chosen files a book and gives it a title, by keyboard', async () => {
    const { user, opener, dialog } = await openCorrection('Split book')
    post.mockResolvedValue({ data: { data: administered(aBook({ publicId: 'new-book' })) } })
    patch.mockResolvedValue({ data: null })
    const third = await dialog.findByRole('checkbox', { name: '03.mp3' })
    expect(dialog.getByRole('button', { name: 'Next' })).toBeDisabled()

    dialog.getByRole('checkbox', { name: '01.mp3' }).focus()
    await user.keyboard('{ArrowDown}{ArrowDown}')
    expect(third).toHaveFocus()
    await user.keyboard(' {ArrowDown} ')
    expect(dialog.getByRole('status')).toHaveTextContent('2 files, 2 h')
    await user.tab()
    await user.tab()
    await user.keyboard('{Enter}')
    expect(dialog.getByText(/^The new book gets 2 files, 2 h\. “Salt Road” keeps 2 files/)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
    await user.tab()
    await user.keyboard('{Enter}')

    const naming = within(await screen.findByRole('dialog', { name: 'Name the new book' }))
    expect(post).toHaveBeenCalledWith('/api/admin/audiobooks/salt-road/split', { files: ['part-3', 'part-4'] })
    const title = naming.getByRole('textbox', { name: 'Title' })
    expect(title).toHaveFocus()
    await user.clear(title)
    await user.type(title, 'Low Water{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/audiobooks/new-book', { title: 'Low Water' })
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('chooses all files between two with Shift, and leaves the book at least one', async () => {
    const { user, dialog } = await openCorrection('Split book')
    const file = (name: string) => dialog.getByRole('checkbox', { name })
    await user.click(await dialog.findByRole('checkbox', { name: '02.mp3' }))

    await user.keyboard('{Shift>}')
    await user.click(file('04.mp3'))
    await user.keyboard('{/Shift}')
    expect(dialog.getByRole('status')).toHaveTextContent('3 files, 3 h')
    expect(dialog.getByRole('button', { name: 'Next' })).toBeEnabled()

    await user.click(file('01.mp3'))
    expect(dialog.getByRole('button', { name: 'Next' })).toBeDisabled()
  })

  it('shows why the server refuses', async () => {
    const { user, dialog } = await openCorrection('Split book')
    post.mockRejectedValue(refusedWith(409, 'At least one file has to stay in the book.'))
    await user.click(await dialog.findByRole('checkbox', { name: '01.mp3' }))
    await user.click(dialog.getByRole('button', { name: 'Next' }))
    await user.click(dialog.getByRole('button', { name: 'Split book' }))

    expect(await dialog.findByRole('alert')).toHaveTextContent('At least one file has to stay in the book.')
  })
})
