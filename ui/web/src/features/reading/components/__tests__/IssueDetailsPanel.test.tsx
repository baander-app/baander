import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { saveFile } from '@/shared/utils/save-file'
import {
  aComic,
  anIssueOf,
  aPublication,
  dayName,
  details,
  known,
  pageOf,
  refusedWith,
  renderAt,
} from '../../__tests__/fixtures'
import type { IssueCopy, IssueDesignation, IssueDetail, IssueSummary, Publication } from '../../api/types'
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
  /** How many pages the list of issues has. */
  pages: number
  publications: Publication[]
} = { issue: details(anIssueOf('2026-12-17')), issues: [], pages: 1, publications: [] }

async function answer(url: string) {
  if (url === '/api/reading/publications') return pageOf(server.publications)
  if (url === '/api/reading/publications/harbour') return { data: aPublication() }
  if (/^\/api\/reading\/publications\/[^/]+\/issues$/.test(url)) return pageOf(server.issues, { last_page: server.pages })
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
  await panel.findByRole('heading', { name: server.issue.publication.title })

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
    pages: 1,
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

    expect(panel.getByRole('link', { name: 'Read' })).toHaveAttribute('href', '/reading/issues/2026-12-17')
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
      designation: known({ date: '2026-12-17', week: 51, number: 12, year: 2026 }),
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
    const { user, dialog } = await openCorrection('Correct title')
    const title = dialog.getByRole('textbox', { name: 'Title' })

    await user.clear(title)
    await user.type(title, 'Garden Almanac{Enter}')

    expect(await dialog.findByRole('alert')).toHaveTextContent('Another title has this name.')
    expect(title).toHaveValue('Garden Almanac')
    expect(dialog.getByRole('button', { name: 'Save' })).toBeEnabled()
    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', { title: 'Garden Almanac' })
  })
})

describe('correcting a title', () => {
  it('sends the direction alone when nothing else changed', async () => {
    patch.mockResolvedValue({ data: null })
    const { user, dialog } = await openCorrection('Correct title')
    const direction = within(dialog.getByRole('group', { name: 'Reading direction' }))
    const save = dialog.getByRole('button', { name: 'Save' })
    expect(direction.getByRole('radio', { name: 'Left to right' })).toBeChecked()
    expect(save).toBeDisabled()

    await user.click(direction.getByRole('radio', { name: 'Right to left' }))
    await user.click(save)

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', { rightToLeft: true })
  })

  it('sends both when both changed, and nothing for a choice that was taken back', async () => {
    const { publication } = server.issue
    server.issue = details(anIssueOf('2026-12-17', { publication: { ...publication, rightToLeft: true } }), { copies: COPIES })
    patch.mockResolvedValue({ data: null })
    const { user, dialog } = await openCorrection('Correct title')
    await user.click(dialog.getByRole('radio', { name: 'Left to right' }))
    await user.click(dialog.getByRole('radio', { name: 'Right to left' }))
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()

    await user.click(dialog.getByRole('radio', { name: 'Left to right' }))
    await user.type(dialog.getByRole('textbox', { name: 'Title' }), ' Extra {Enter}')

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', {
      title: 'Harbour Weekly Extra',
      rightToLeft: false,
    })
  })
})

describe('correcting the language of a title', () => {
  beforeEach(() => {
    // jsdom has neither, and the list of languages asks for both when it opens.
    Element.prototype.hasPointerCapture = () => false
    Element.prototype.scrollIntoView = () => undefined
  })

  const inLanguage = (language: string | null) => {
    const { publication } = server.issue
    server.issue = details(anIssueOf('2026-12-17', { publication: { ...publication, language } }), { copies: COPIES })
    patch.mockResolvedValue({ data: null })
  }
  const choose = async ({ user, dialog }: Awaited<ReturnType<typeof openCorrection>>, name: string) => {
    await user.click(dialog.getByRole('combobox', { name: 'Language' }))
    await user.click(screen.getByRole('option', { name }))
  }

  it('offers languages that the server cannot find, and sends the chosen one alone', async () => {
    inLanguage(null)
    const opened = await openCorrection('Correct title')
    expect(opened.dialog.getByRole('combobox', { name: 'Language' })).toHaveTextContent('No language')
    expect(opened.dialog.getByText(/^The title, the direction and the language count/)).toBeInTheDocument()

    await choose(opened, 'Icelandic')
    await opened.user.click(opened.dialog.getByRole('button', { name: 'Save' }))

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', { language: 'is' })
  })

  it('gives the title back to the server with an empty language, and sends nothing for one that was taken back', async () => {
    inLanguage('da')
    const opened = await openCorrection('Correct title')
    const save = opened.dialog.getByRole('button', { name: 'Save' })
    await opened.user.click(opened.dialog.getByRole('combobox', { name: 'Language' }))
    expect(screen.getByRole('option', { name: 'Danish' })).toHaveAttribute('aria-selected', 'true')
    expect(screen.queryByRole('option', { name: 'No language' })).toBeNull()
    await opened.user.click(screen.getByRole('option', { name: 'Norwegian' }))
    await choose(opened, 'Danish')
    expect(save).toBeDisabled()

    await choose(opened, 'Let the server find it')
    await opened.user.click(save)

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/publications/harbour', { language: '' })
  })

  it('names a language that the list does not have', async () => {
    inLanguage('mi')
    const { dialog } = await openCorrection('Correct title')

    expect(dialog.getByRole('combobox', { name: 'Language' })).toHaveTextContent('M\u0101ori')
  })

  it('is not there for a comic', async () => {
    server.issue = details(aComic('2026-12-17', { number: 12 }), { copies: COPIES })
    const { dialog } = await openCorrection('Correct title')

    expect(dialog.queryByRole('combobox', { name: 'Language' })).toBeNull()
    expect(dialog.getByText(/^The title and the direction count/)).toBeInTheDocument()
  })
})

describe('correcting a comic', () => {
  const NIGHT = { number: 12, year: 2019, name: 'The Long Night' }
  const show = (designation: Partial<IssueDesignation>) => {
    server.issue = details(aComic('2026-12-17', designation), { copies: COPIES })
    server.issues = [server.issue]
  }

  it('has its name, number, year and date, and no week', async () => {
    show(NIGHT)
    const { dialog } = await openCorrection('Correct issue')

    expect(dialog.getAllByRole('textbox').map(field => (field as HTMLInputElement).labels?.[0].textContent))
      .toEqual(['Name', 'Number', 'Year', 'Date'])
    expect(dialog.getByRole('textbox', { name: 'Name' })).toHaveValue('The Long Night')
  })

  it('takes the spaces of a name and sends it without those around it', async () => {
    show({ number: 12, year: 2019 })
    patch.mockResolvedValue({ data: null })
    const { user, dialog } = await openCorrection('Correct issue')

    await user.type(dialog.getByRole('textbox', { name: 'Name' }), ' The Long Night ')
    expect(dialog.getByRole('textbox', { name: 'Name' })).toHaveValue(' The Long Night ')
    await user.click(dialog.getByRole('button', { name: 'Save' }))

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { name: 'The Long Night' })
  })

  it('sends an emptied name as null', async () => {
    show(NIGHT)
    patch.mockResolvedValue({ data: null })
    const { user, dialog } = await openCorrection('Correct issue')

    await user.clear(dialog.getByRole('textbox', { name: 'Name' }))
    await user.type(dialog.getByRole('textbox', { name: 'Name' }), '  ')
    await user.click(dialog.getByRole('button', { name: 'Save' }))

    expect(patch).toHaveBeenCalledWith('/api/admin/reading/issues/2026-12-17', { name: null })
  })

  it('shows the story with the facts, and the number as the name', async () => {
    show(NIGHT)
    const { panel } = await renderPanel()

    expect(panel.getByText('No. 12, 2019')).toBeInTheDocument()
    expect(panel.getByText('The Long Night').parentElement).toHaveTextContent('The Long Night · 24 pages')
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

  it('offers a comic no magazine to be joined with, and says why the list is empty', async () => {
    server.issue = details(aComic('2026-12-17', { number: 12, year: 2019 }), { copies: COPIES })
    server.issues = [server.issue, anIssueOf('2026-12-10')]
    const { dialog } = await openCorrection('Join with another issue')

    expect(await dialog.findByText(
      'A comic and a magazine cannot be one issue, and this title has no other issue of the same kind.',
    )).toBeInTheDocument()
    expect(dialog.queryByRole('radio')).toBeNull()
  })

  it('speaks of the page alone while the title has more of them', async () => {
    server.issue = details(aComic('2026-12-17', { number: 12, year: 2019 }), { copies: COPIES })
    server.issues = [server.issue, anIssueOf('2026-12-10')]
    server.pages = 2
    const { dialog } = await openCorrection('Join with another issue')

    expect(await dialog.findByText(
      'A comic and a magazine cannot be one issue, and this page has no issue of the same kind.',
    )).toBeInTheDocument()
  })

  it('says that a title has nothing to join when the issue is its only one', async () => {
    server.issues = [server.issue]
    const { dialog } = await openCorrection('Join with another issue')

    expect(await dialog.findByText('This title has no other issue. Move the other issue to this title first.'))
      .toBeInTheDocument()
  })

  it('shows the story of a comic beside its number, and the reason of a server that refuses the join', async () => {
    server.issue = details(aComic('2026-12-17', { number: 12, year: 2019 }), { copies: COPIES })
    server.issues = [server.issue, aComic('night', { number: 13, year: 2019, name: 'The Long Night' })]
    post.mockRejectedValue(refusedWith(422, 'A comic and a magazine cannot be one issue.'))
    const { user, dialog } = await openCorrection('Join with another issue')

    const other = await dialog.findByRole('radio', { name: 'No. 13, 2019 · The Long Night' })
    await user.click(other)
    await user.click(dialog.getByRole('button', { name: 'Join issues' }))

    expect(await dialog.findByRole('alert')).toHaveTextContent('A comic and a magazine cannot be one issue.')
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
