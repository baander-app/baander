import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { saveFile } from '@/shared/utils/save-file'
import {
  anIssueOf,
  aPublication,
  dayName,
  details,
  pageOf,
  refusedWith,
  renderAt,
} from '../../__tests__/fixtures'
import type { IssueCopy, IssueDetail, IssueSummary, Publication } from '../../api/types'
import { PublicationPage } from '../../pages/PublicationPage'
import { IssueDetailsPanel } from '../IssueDetailsPanel'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}))
vi.mock('@/shared/utils/save-file', () => ({ saveFile: vi.fn() }))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)
const post = vi.mocked(AXIOS_INSTANCE.post)

function aCopy(publicId: string, path: string, changes: Partial<IssueCopy> = {}): IssueCopy {
  return { publicId, path, size: 52_428_800, available: true, hasText: true, pageCount: 64, ...changes }
}

const COPIES = [
  aCopy('first', 'Harbour Weekly/December 17.pdf'),
  aCopy('second', 'Harbour Weekly/week 51.pdf', { available: false }),
]

const server: {
  issue: IssueDetail
  issues: IssueSummary[]
  publications: Publication[]
} = { issue: details(anIssueOf('2026-12-17')), issues: [], publications: [] }

async function answer(url: string) {
  if (url === '/api/reading/publications') return pageOf(server.publications)
  if (url === '/api/reading/publications/harbour') return { data: aPublication() }
  if (url === '/api/reading/publications/harbour/issues') return pageOf(server.issues)
  if (url === '/api/reading/issues/2026-12-17/file') return new Blob(['%PDF'])
  return { data: server.issue }
}

const PAGES = [{
  path: '/reading/publications/:publicationId',
  element: (
    <>
      <PublicationPage />
      <aside aria-label="Details">
        <IssueDetailsPanel issueId="2026-12-17" />
      </aside>
    </>
  ),
}]

async function renderPanel() {
  const user = userEvent.setup()
  renderAt('/reading/publications/harbour', PAGES)
  const panel = within(screen.getByRole('complementary', { name: 'Details' }))
  await panel.findByRole('heading', { name: 'Harbour Weekly' })

  return { user, panel }
}

async function openCorrection(name: string) {
  const { user, panel } = await renderPanel()
  const opener = panel.getByRole('button', { name })
  opener.focus()
  await user.keyboard('{Enter}')

  return { user, opener, dialog: within(await screen.findByRole('dialog', { name })) }
}

beforeEach(() => {
  Object.assign(server, {
    issue: details(anIssueOf('2026-12-17'), { copies: COPIES }),
    issues: [anIssueOf('2026-12-17'), anIssueOf('2026-12-10')],
    publications: [aPublication(), aPublication({ publicId: 'garden', title: 'Garden Almanac', issueCount: 9 })],
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('the details of an issue', () => {
  it('names both files of an issue with two copies, which has one card', async () => {
    const { panel } = await renderPanel()

    const copies = within(panel.getByRole('list', { name: 'Copies' }))
    expect(copies.getAllByRole('listitem').map(copy => copy.querySelector('span')?.textContent))
      .toEqual(['Harbour Weekly/December 17.pdf', 'Harbour Weekly/week 51.pdf'])
    expect(copies.getByText('50.0 MB, not available')).toBeInTheDocument()
    expect(await screen.findAllByRole('article', { name: dayName('2026-12-17') })).toHaveLength(1)
  })

  it('shows a member neither files nor corrections', async () => {
    server.issue = details(anIssueOf('2026-12-17'))
    const { panel } = await renderPanel()

    expect(panel.getByRole('link', { name: 'Open' })).toHaveAttribute('href', '/reading/issues/2026-12-17')
    expect(panel.queryByRole('list', { name: 'Copies' })).toBeNull()
    expect(panel.queryByRole('button', { name: 'Correct issue' })).toBeNull()
    expect(panel.queryByRole('button', { name: 'Download' })).toBeNull()
  })

  it('saves the original file under the name of the issue for a member who may download', async () => {
    server.issue = details(anIssueOf('2026-12-17'), { canDownload: true })
    const { user, panel } = await renderPanel()

    await user.click(panel.getByRole('button', { name: 'Download' }))

    await waitFor(() => expect(saveFile)
      .toHaveBeenCalledWith(expect.any(Blob), `Harbour Weekly, ${dayName('2026-12-17')}.pdf`))
  })
})

describe('correcting an issue', () => {
  it('moves it to its place without a reload', async () => {
    const { user, opener, dialog } = await openCorrection('Correct issue')
    patch.mockImplementation(async () => {
      server.issue = details(anIssueOf('2027-01-07', { publicId: '2026-12-17' }), { copies: COPIES })
      server.issues = [anIssueOf('2027-01-07', { publicId: '2026-12-17' }), anIssueOf('2026-12-10')]
      return { data: { data: server.issue } }
    })

    await user.clear(dialog.getByRole('textbox', { name: 'Date' }))
    await user.type(dialog.getByRole('textbox', { name: 'Date' }), '2027-01-07{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { date: '2027-01-07' })
    expect(within(screen.getByRole('region', { name: '2027' })).getByRole('article'))
      .toHaveAccessibleName(dayName('2027-01-07'))
    expect(within(screen.getByRole('region', { name: '2026' })).getByRole('article'))
      .toHaveAccessibleName(dayName('2026-12-10'))
  })

  it('sends an emptied field as null, and nothing that did not change', async () => {
    server.issue = details(anIssueOf('2026-12-17', {
      designation: { date: '2026-12-17', week: 51, number: 12, year: 2026 },
    }), { copies: COPIES })
    patch.mockResolvedValue({ data: { data: server.issue } })
    const { user, dialog } = await openCorrection('Correct issue')

    await user.clear(dialog.getByRole('textbox', { name: 'Week' }))
    await user.click(dialog.getByRole('button', { name: 'Save' }))

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { week: null })
  })

  it('explains a date it cannot send beside the field', async () => {
    const { user, dialog } = await openCorrection('Correct issue')
    const date = dialog.getByRole('textbox', { name: 'Date' })

    await user.clear(date)
    await user.type(date, '17.12.2026')

    expect(date).toHaveAccessibleDescription('Write the day as 2026-12-17, or the month as 2026-12.')
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()
  })

  it('keeps the dialog and what was entered when the server refuses, and says why', async () => {
    patch.mockRejectedValue(refusedWith(422, 'Another title has this name.'))
    const { user, dialog } = await openCorrection('Rename title')
    const title = dialog.getByRole('textbox', { name: 'Title' })

    await user.clear(title)
    await user.type(title, 'Garden Almanac{Enter}')

    expect(await dialog.findByRole('alert')).toHaveTextContent('Another title has this name.')
    expect(title).toHaveValue('Garden Almanac')
    expect(dialog.getByRole('button', { name: 'Rename' })).toBeEnabled()
    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', { title: 'Garden Almanac' })
  })
})

describe('moving an issue', () => {
  it('offers the other titles of its library', async () => {
    patch.mockResolvedValue({ data: { data: server.issue } })
    const { user, dialog } = await openCorrection('Move to another title')

    await user.click(await dialog.findByRole('radio', { name: /Garden Almanac/ }))
    expect(dialog.queryByRole('radio', { name: /Harbour Weekly/ })).toBeNull()
    await user.click(dialog.getByRole('button', { name: 'Move issue' }))

    expect(get).toHaveBeenCalledWith('/api/reading/publications', expect.objectContaining({
      params: { page: 1, limit: 20, library: 'newsstand' },
    }))
    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { publication: 'garden' })
  })

  it('makes a new title of what was entered', async () => {
    patch.mockResolvedValue({ data: { data: server.issue } })
    const { user, dialog } = await openCorrection('Move to another title')

    await user.type(dialog.getByRole('textbox'), 'Harbour Extra')
    await user.click(dialog.getByRole('radio', { name: /^Harbour Extra/ }))
    await user.click(dialog.getByRole('button', { name: 'Move issue' }))

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { newPublicationTitle: 'Harbour Extra' })
  })
})

describe('the copies of an issue', () => {
  it('joins the chosen issue into the one that is shown', async () => {
    post.mockResolvedValue({ data: null })
    const { user, dialog } = await openCorrection('Join with another issue')

    const other = await dialog.findByRole('radio', { name: dayName('2026-12-10') })
    expect(dialog.queryByRole('radio', { name: dayName('2026-12-17') })).toBeNull()
    await user.click(other)
    await user.click(dialog.getByRole('button', { name: 'Join issues' }))

    expect(post).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17/join', { issue: '2026-12-10' })
  })

  it('separates a copy, and keeps the focus in the details when its button is gone', async () => {
    const { user, panel } = await renderPanel()
    post.mockImplementation(async () => {
      server.issue = details(anIssueOf('2026-12-17'), { copies: COPIES.slice(0, 1) })
      return { data: { data: details(anIssueOf('2026-12-18')) } }
    })

    await user.click(panel.getByRole('button', { name: 'Separate copy Harbour Weekly/week 51.pdf' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Separate copy' }))
    expect(dialog.getByText('Harbour Weekly/week 51.pdf')).toBeInTheDocument()
    await user.click(dialog.getByRole('button', { name: 'Separate copy' }))

    expect(post).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17/separate', { copy: 'second' })
    await waitFor(() => expect(panel.getByRole('heading', { name: 'File' })).toHaveFocus())
    expect(panel.queryByRole('button', { name: /^Separate copy/ })).toBeNull()
  })
})
