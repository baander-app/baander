import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aBook } from '@/features/audiobooks/__tests__/fixtures'
import type { BookReview } from '@/features/audiobooks/api/types'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { pageOf, refusedWith, renderAt } from '../../../../../../tests/pages'
import { AudiobookReviewTable } from '../AudiobookReviewTable'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)

const folkTale: BookReview = {
  audiobook: aBook({ publicId: 'folk-tale', title: 'The Mill on the Fjord', authors: [] }),
  filePublicId: null,
  path: 'The Mill on the Fjord/01.mp3',
  reason: 'no_author',
}
const damaged: BookReview = {
  audiobook: aBook(),
  filePublicId: 'part-2',
  path: 'Nora Ellis/Salt Road/02.mp3',
  reason: 'damaged',
}

function mount() {
  renderAt('/', [{ path: '/', element: <AudiobookReviewTable /> }])
  return userEvent.setup()
}

async function menuOf(user: ReturnType<typeof userEvent.setup>, path: string) {
  await user.click(await screen.findByRole('button', { name: `Correct ${path}` }))
  return within(await screen.findByRole('menu'))
}

beforeEach(() => {
  get.mockResolvedValue({ data: pageOf([folkTale, damaged]) })
})

afterEach(() => {
  cleanup()
  vi.resetAllMocks()
})

describe('the review of audiobook libraries', () => {
  it('gives the reason of each book and file', async () => {
    mount()

    const table = await screen.findByRole('table', { name: 'Audiobook reviews' })
    const [, first, second] = within(table).getAllByRole('row')
    expect(within(first).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['The Mill on the FjordThe Mill on the Fjord/01.mp3', 'Nothing names the author', 'Correct'])
    expect(within(second).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['Salt RoadNora Ellis/Salt Road/02.mp3', 'File is damaged. Replace it and scan again', 'Correct'])
  })

  it('takes a book that has no author off the list, and keeps the focus when its row is gone', async () => {
    const user = mount()
    patch.mockImplementation(async () => {
      get.mockResolvedValue({ data: pageOf([damaged]) })
      return { data: null }
    })
    await user.click((await menuOf(user, folkTale.path)).getByRole('menuitem', { name: 'Leave without an author' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Leave without an author' }))

    await user.click(dialog.getByRole('button', { name: 'Leave without an author' }))

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Audiobook reviews' })).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/audiobooks/folk-tale', { authors: [] })
    expect(screen.queryByText(folkTale.path)).toBeNull()
  })

  it('offers that only where the author is missing', async () => {
    const user = mount()

    const menu = await menuOf(user, damaged.path)

    expect(menu.getAllByRole('menuitem').map(item => item.textContent))
      .toEqual(['Correct details', 'Choose cover', 'Join with another book', 'Split book'])
  })

  it('says when nothing needs review, and when the list could not be loaded', async () => {
    get.mockRejectedValueOnce(refusedWith(404, 'Not found')).mockResolvedValue({ data: pageOf([]) })
    const user = mount()
    expect(await screen.findByRole('alert')).toHaveTextContent('Audiobook reviews could not be loaded.')

    await user.click(screen.getByRole('button', { name: 'Retry audiobook reviews' }))

    expect(await screen.findByText('No audiobook needs review.')).toBeInTheDocument()
  })
})
