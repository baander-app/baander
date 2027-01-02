import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aComic, anIssue, known, pageOf, refusedWith, renderAt } from '@/features/reading/__tests__/fixtures'
import type { ReadingReview } from '@/features/reading/api/hooks'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { ReadingReviewTable } from '../ReadingReviewTable'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)

const unnamed: ReadingReview = {
  issue: anIssue('almanac', { publication: { publicId: 'garden', title: 'Garden Almanac', rightToLeft: false, language: null } }),
  copy: { publicId: 'almanac-file', path: 'Garden Almanac.pdf' },
  reason: 'no_issue_in_name',
}
const protectedFile: ReadingReview = {
  issue: anIssue('week-52', { designation: known({ week: 52, year: 2026 }), state: 'encrypted' }),
  copy: { publicId: 'week-52-file', path: 'Harbour Weekly/week 52.pdf' },
  reason: 'encrypted',
}

function mount() {
  renderAt('/', [{ path: '/', element: <ReadingReviewTable /> }])
  return userEvent.setup()
}

beforeEach(() => {
  get.mockResolvedValue({ data: pageOf([unnamed, protectedFile]) })
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('the review of reading libraries', () => {
  it('gives the reason of each file', async () => {
    mount()

    const table = await screen.findByRole('table', { name: 'Reading reviews' })
    const [, first, second] = within(table).getAllByRole('row')
    expect(within(first).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['Garden AlmanacGarden Almanac.pdf', 'No issue in the file name', 'Correct'])
    expect(within(second).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['Harbour WeeklyWeek 52, 2026Harbour Weekly/week 52.pdf', 'File is protected by a password', 'Correct'])
  })

  it('names a comic by its number and its story', async () => {
    get.mockResolvedValue({
      data: pageOf([{
        issue: aComic('night', { number: 12, year: 2019, name: 'The Long Night' }, { state: 'unsupported' }),
        copy: { publicId: 'night-file', path: 'Sample Tales/Sample Tales 012 (2019).cbr' },
        reason: 'unsupported',
      }] satisfies ReadingReview[]),
    })
    mount()

    const table = await screen.findByRole('table', { name: 'Reading reviews' })
    expect(within(table).getAllByRole('cell').map(cell => cell.textContent)).toEqual([
      'Sample TalesNo. 12, 2019 · The Long NightSample Tales/Sample Tales 012 (2019).cbr',
      'This server cannot open files of this kind',
      'Correct',
    ])
  })

  it('corrects an issue by keyboard, and keeps the focus when its row is gone', async () => {
    const user = mount()
    patch.mockImplementation(async () => {
      get.mockResolvedValue({ data: pageOf([protectedFile]) })
      return { data: null }
    })
    const correct = await screen.findByRole('button', { name: 'Correct Garden Almanac.pdf' })
    correct.focus()
    await user.keyboard('{Enter}')
    await user.keyboard('{Enter}')
    const dialog = within(await screen.findByRole('dialog', { name: 'Correct issue' }))

    await user.type(dialog.getByRole('textbox', { name: 'Year' }), '2026')
    await user.type(dialog.getByRole('textbox', { name: 'Number' }), '1{Enter}')

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Reading reviews' })).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/almanac', { number: 1, year: 2026 })
    expect(screen.queryByText('Garden Almanac.pdf')).toBeNull()
  })

  it('goes back to the page before when a correction empties the last one', async () => {
    let corrected = false
    get.mockImplementation(async (_, config) => {
      const { page } = config?.params as { page: number }
      if (page === 1) return { data: pageOf([protectedFile], { last_page: corrected ? 1 : 2 }) }
      return { data: pageOf(corrected ? [] : [unnamed], { current_page: 2, last_page: corrected ? 1 : 2 }) }
    })
    patch.mockImplementation(async () => {
      corrected = true
      return { data: null }
    })
    const user = mount()
    await user.click(await screen.findByRole('button', { name: 'Next' }))
    await user.click(await screen.findByRole('button', { name: 'Correct Garden Almanac.pdf' }))
    await user.click(await screen.findByRole('menuitem', { name: 'Correct issue' }))

    await user.type(await screen.findByRole('textbox', { name: 'Year' }), '2026')
    await user.type(screen.getByRole('textbox', { name: 'Number' }), '4{Enter}')

    expect(await screen.findByText('Harbour Weekly/week 52.pdf')).toBeInTheDocument()
    expect(screen.queryByRole('navigation', { name: 'Pages of reading reviews' })).toBeNull()
  })

  it('returns the focus to the button of the row when the dialog is cancelled', async () => {
    const user = mount()
    const correct = await screen.findByRole('button', { name: 'Correct Garden Almanac.pdf' })
    await user.click(correct)
    await user.click(await screen.findByRole('menuitem', { name: 'Correct title' }))
    await screen.findByRole('dialog', { name: 'Correct title' })

    await user.keyboard('{Escape}')

    await waitFor(() => expect(correct).toHaveFocus())
    expect(patch).not.toHaveBeenCalled()
  })

  it('says when nothing needs review, and when the list could not be loaded', async () => {
    get.mockRejectedValueOnce(refusedWith(404, 'Not found')).mockResolvedValue({ data: pageOf([]) })
    const user = mount()
    expect(await screen.findByRole('alert')).toHaveTextContent('Reading reviews could not be loaded.')

    await user.click(screen.getByRole('button', { name: 'Retry reading reviews' }))

    expect(await screen.findByText('No magazine, newspaper or comic needs review.')).toBeInTheDocument()
  })
})
