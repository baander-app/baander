import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Toaster } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import {
  getReadingMarks,
  readingIssueBookmarkRemove,
  readingIssueBookmarkSet,
} from '@/shared/api-client/gen/endpoints'
import { anIssueOf, dayName, pageOf, refusedWith, renderAt } from '../../__tests__/fixtures'
import type { MarkInIssue } from '../../api/types'
import { ReadingMarksPage } from '../ReadingMarksPage'

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  getReadingMarks: vi.fn(),
  readingIssueBookmarkRemove: vi.fn(),
  readingIssueBookmarkSet: vi.fn(),
}))
vi.spyOn(AXIOS_INSTANCE, 'get').mockResolvedValue({ data: new Blob() })

const read = vi.mocked(getReadingMarks)

function aMarkIn(date: string, page: number, note: string | null = null): MarkInIssue {
  return {
    publicId: `${date}-${page}`,
    kind: 'bookmark',
    page,
    note,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
    issue: anIssueOf(date),
  }
}

const openPage = (address = '/reading/bookmarks') => renderAt(address, [
  { path: '/reading/bookmarks', element: <><ReadingMarksPage /><Toaster /></> },
  { path: '/reading/issues/:issueId', element: <p>The reader</p> },
])

beforeEach(() => {
  read.mockReset()
  vi.mocked(readingIssueBookmarkRemove).mockReset()
  vi.mocked(readingIssueBookmarkSet).mockReset()
  // jsdom has no pointer capture, which a notice takes when it is pressed.
  HTMLElement.prototype.setPointerCapture = () => undefined
})

describe('the bookmarks of all issues', () => {
  it('names the title, the issue, the page and the note of each, and opens the issue there', async () => {
    read.mockResolvedValue(pageOf([aMarkIn('2026-12-17', 40, 'The harbour library'), aMarkIn('2026-12-10', 3)]))
    const { router } = openPage()

    const [first, second] = await screen.findAllByRole('link')
    expect(first).toHaveTextContent('Harbour Weekly')
    expect(first).toHaveTextContent(`${dayName('2026-12-17')}, page 40`)
    expect(first).toHaveTextContent('The harbour library')
    expect(second).toHaveTextContent(`${dayName('2026-12-10')}, page 3`)

    await userEvent.click(first)
    expect(router.state.location).toMatchObject({ pathname: '/reading/issues/2026-12-17', search: '?page=40' })
  })

  it('says how to make a bookmark when there is none', async () => {
    read.mockResolvedValue(pageOf<MarkInIssue>([]))
    openPage()
    expect(await screen.findByText('No bookmarks yet. Press Bookmark while you read a page.')).toBeVisible()
  })

  it('searches the notes on the server, and keeps the words in the address', async () => {
    read.mockResolvedValue(pageOf<MarkInIssue>([]))
    const { router } = openPage()
    await userEvent.type(await screen.findByRole('textbox', { name: 'Words in your notes' }), 'harbour library{Enter}')

    expect(await screen.findByText('No bookmark has these words.')).toBeVisible()
    expect(read.mock.lastCall?.[0]).toEqual({ page: 1, limit: 50, q: 'harbour library' })
    expect(router.state.location.search).toBe('?q=harbour+library')
  })

  it('turns to the next fifty', async () => {
    read.mockResolvedValue(pageOf([aMarkIn('2026-12-17', 40)], { last_page: 2 }))
    openPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Next' }))
    expect(read.mock.lastCall?.[0]).toEqual({ page: 2, limit: 50 })
  })

  it('offers to load again after a failure', async () => {
    read.mockRejectedValue(refusedWith(404, 'Gone'))
    openPage()
    expect(await screen.findByText('The bookmarks could not be loaded.')).toBeVisible()
    read.mockResolvedValue(pageOf([aMarkIn('2026-12-17', 40)]))
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('link')).toBeVisible()
  })
})

describe('the menu of a bookmark', () => {
  /** What the server stores, the last changed first. */
  let stored: MarkInIssue[]

  beforeEach(() => {
    stored = [aMarkIn('2026-12-17', 40, 'The harbour library'), aMarkIn('2026-12-10', 3)]
    read.mockImplementation(async () => pageOf([...stored]))
    vi.mocked(readingIssueBookmarkRemove).mockImplementation(async (issueId, page) => {
      stored = stored.filter(mark => mark.issue.publicId !== issueId || mark.page !== page)
    })
    vi.mocked(readingIssueBookmarkSet).mockImplementation(async (issueId, page, { note }) => {
      const mark = aMarkIn(issueId, page, note || null)
      stored = [mark, ...stored.filter(other => other.publicId !== mark.publicId)]

      return { data: mark }
    })
  })

  async function choose(name: string, day: string) {
    const label = new RegExp(`^Actions for the bookmark of page \\d+ in Harbour Weekly, ${dayName(day)}$`)
    await userEvent.click(await screen.findByRole('button', { name: label }))
    await userEvent.click(screen.getByRole('menuitem', { name }))
  }

  it('removes it, leads the focus to the next one, and Undo brings it back with its note', async () => {
    openPage()
    await choose('Remove the bookmark', '2026-12-17')

    await waitFor(() => expect(screen.getAllByRole('link')).toHaveLength(1))
    expect(readingIssueBookmarkRemove).toHaveBeenCalledExactlyOnceWith('2026-12-17', 40)
    await waitFor(() => expect(screen.getByRole('link')).toHaveFocus())
    expect(await screen.findByText('The bookmark of page 40 was removed')).toBeVisible()

    await userEvent.click(screen.getByRole('button', { name: 'Undo' }))
    expect(readingIssueBookmarkSet).toHaveBeenCalledExactlyOnceWith('2026-12-17', 40, { note: 'The harbour library' })
    expect(await screen.findByText('The harbour library')).toBeVisible()
  })

  it('leads the focus to the title of the page after the last one', async () => {
    stored = [aMarkIn('2026-12-10', 3)]
    openPage()
    await choose('Remove the bookmark', '2026-12-10')

    expect(await screen.findByText('No bookmarks yet. Press Bookmark while you read a page.')).toBeVisible()
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Bookmarks' })).toHaveFocus())
  })

  it('shows a bookmark again that the server did not remove', async () => {
    vi.mocked(readingIssueBookmarkRemove).mockRejectedValue(refusedWith(500, 'Internal error'))
    openPage()
    await choose('Remove the bookmark', '2026-12-17')
    expect(await screen.findByText('The bookmark of page 40 could not be removed. Try again.')).toBeVisible()
    expect(screen.getAllByRole('link')).toHaveLength(2)
  })

  it('writes a note in the issue of its row, and keeps a refused one in the field', async () => {
    vi.mocked(readingIssueBookmarkSet).mockRejectedValueOnce(refusedWith(500, 'Internal error'))
    openPage()
    await choose('Add a note', '2026-12-10')
    const dialog = within(await screen.findByRole('dialog', { name: 'Page 3' }))
    await userEvent.type(dialog.getByRole('textbox', { name: 'Note' }), 'For Ove')
    await userEvent.click(dialog.getByRole('button', { name: 'Save' }))
    expect(await dialog.findByRole('alert')).toHaveTextContent('The note could not be saved. Try again.')
    expect(dialog.getByRole('textbox')).toHaveValue('For Ove')

    await userEvent.click(dialog.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('The note was saved')).toBeVisible()
    expect(readingIssueBookmarkSet).toHaveBeenLastCalledWith('2026-12-10', 3, { note: 'For Ove' })
    expect(screen.queryByRole('dialog')).toBeNull()
    const row = (await screen.findByText('For Ove')).closest('a')
    await waitFor(() => expect(row).toHaveFocus())
  })
})
