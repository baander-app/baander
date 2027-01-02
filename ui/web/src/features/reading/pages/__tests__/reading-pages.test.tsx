import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import {
  aComic,
  anIssue,
  anIssueOf,
  aPublication,
  begun,
  dayName,
  NOT_BEGUN,
  pageOf,
  READ,
  refusedWith,
  renderAt,
} from '../../__tests__/fixtures'
import type { IssueSummary, PageSearch, Publication } from '../../api/types'
import { PublicationPage } from '../PublicationPage'
import { PublicationsPage } from '../PublicationsPage'
import { ReadingHomePage } from '../ReadingHomePage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)

const server: {
  publications: Publication[]
  issues: IssueSummary[]
  unfinished: IssueSummary[]
  found: PageSearch
} = { publications: [], issues: [], unfinished: [], found: { total: 0, issues: [] } }

const PAGES = [
  { path: '/reading', element: <ReadingHomePage /> },
  { path: '/reading/publications', element: <PublicationsPage /> },
  { path: '/reading/publications/:publicationId', element: <PublicationPage /> },
  { path: '/reading/issues/:issueId', element: <p>The reader</p> },
]

async function answer(url: string) {
  if (url === '/api/user/continue-reading') return pageOf(server.unfinished)
  if (url === '/api/reading/publications') return pageOf(server.publications)
  if (url === '/api/reading/search') return { data: server.found }
  if (url.endsWith('/issues')) return pageOf(server.issues)

  const publication = server.publications.find(({ publicId }) => url.endsWith(`/${publicId}`))
  if (!publication) throw refusedWith(404, 'Not found')
  return { data: publication }
}

/** The menu of the element, as the right mouse button opens it. */
async function openMenu(user: ReturnType<typeof userEvent.setup>, element: HTMLElement) {
  await user.pointer({ keys: '[MouseRight]', target: element })
  return screen.findByRole('menu')
}

beforeEach(() => {
  Object.assign(server, {
    publications: [aPublication()],
    issues: [anIssueOf('2026-12-17'), anIssueOf('2026-12-10')],
    unfinished: [],
    found: { total: 0, issues: [] },
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  useSelectionStore.getState().clear()
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('the home of Reading', () => {
  it('shows the unfinished issues with their page, then the titles with their newest issue', async () => {
    server.unfinished = [anIssueOf('2026-12-10', { reading: begun(12) })]
    renderAt('/reading', PAGES)

    const row = within(await screen.findByRole('region', { name: 'Continue reading' }))
    expect(await row.findByRole('link', { name: `Continue Harbour Weekly, ${dayName('2026-12-10')}` }))
      .toHaveAttribute('href', '/reading/issues/2026-12-10')
    expect(row.getByText('Page 12 of 64')).toBeInTheDocument()

    const titles = within(screen.getByRole('region', { name: 'Titles' }))
    const card = within(await titles.findByRole('article', { name: 'Harbour Weekly' }))
    expect(card.getByText(dayName('2026-12-17'))).toBeInTheDocument()
    expect(card.getByText('2 unread')).toBeInTheDocument()
  })

  it('takes an issue that was marked as read out of Continue reading before the server lists them again', async () => {
    const user = userEvent.setup()
    server.unfinished = [anIssueOf('2026-12-10', { reading: begun(12) })]
    put.mockResolvedValue({ data: { data: READ } })
    renderAt('/reading', PAGES)
    const card = await screen.findByRole('article', { name: `Harbour Weekly, ${dayName('2026-12-10')}` })
    get.mockReturnValue(new Promise(() => undefined))

    const menu = within(await openMenu(user, card))
    expect(menu.getAllByRole('menuitem').map(item => item.textContent)).toEqual(['Continue', 'Mark as read', 'Mark as unread'])
    await user.click(menu.getByRole('menuitem', { name: 'Mark as read' }))

    expect(await screen.findByText('Nothing to continue yet.')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith('/api/reading/issues/2026-12-10/read', { read: true })
  })

  it('leads from a title with several issues to its issues, and from a title with one to that issue', async () => {
    const user = userEvent.setup()
    server.publications = [
      aPublication(),
      aPublication({
        publicId: 'garden',
        title: 'Garden Almanac',
        issueCount: 1,
        unreadCount: 1,
        latestIssue: anIssue('almanac', { publication: { publicId: 'garden', title: 'Garden Almanac', rightToLeft: false, language: null } }),
      }),
    ]
    const { router } = renderAt('/reading', PAGES)

    expect(await screen.findByRole('link', { name: 'Harbour Weekly' })).toHaveAttribute('href', '/reading/publications/harbour')
    await user.click(screen.getByRole('link', { name: 'Garden Almanac' }))

    expect(router.state.location.pathname).toBe('/reading/issues/almanac')
  })

  it('offers to load again what could not be loaded', async () => {
    const user = userEvent.setup()
    get.mockRejectedValue(refusedWith(404, 'Not found'))
    renderAt('/reading', PAGES)
    const titles = within(screen.getByRole('region', { name: 'Titles' }))
    expect(await titles.findByRole('alert')).toHaveTextContent('Titles could not be loaded.')

    get.mockImplementation(async url => ({ data: await answer(url) }))
    await user.click(titles.getByRole('button', { name: 'Retry' }))

    expect(await titles.findByRole('article', { name: 'Harbour Weekly' })).toBeInTheDocument()
  })
})

describe('the search in all issues', () => {
  const line = [
    { text: 'The old ', match: false },
    { text: 'harbour', match: true },
    { text: ' <b>master</b> retires', match: false },
  ]

  it('lists the pages under their issues, and a page opens at once from the keyboard', async () => {
    const user = userEvent.setup()
    server.found = {
      total: 3,
      issues: [
        { issue: anIssueOf('2026-12-17'), pages: [{ page: 12, line }, { page: 40, line }] },
        { issue: anIssueOf('2026-12-10'), pages: [{ page: 3, line }] },
      ],
    }
    const { router } = renderAt('/reading', PAGES)

    await user.type(screen.getByRole('textbox', { name: 'Words on the pages' }), ' harbour {Enter}')

    expect(await screen.findByText('3 pages in 2 issues')).toBeInTheDocument()
    expect(router.state.location.search).toBe('?q=harbour')
    expect(get).toHaveBeenCalledWith('/api/reading/search', expect.objectContaining({ params: { q: 'harbour' } }))
    expect(screen.queryByRole('region', { name: 'Continue reading' })).toBeNull()

    const issue = within(screen.getByRole('article', { name: `Harbour Weekly, ${dayName('2026-12-17')}` }))
    const pages = issue.getAllByRole('link', { name: /^Page/ })
    expect(pages.map(page => page.getAttribute('href')))
      .toEqual(['/reading/issues/2026-12-17?page=12&q=harbour', '/reading/issues/2026-12-17?page=40&q=harbour'])
    pages[1].focus()
    await user.keyboard('{Enter}')
    expect(router.state.location).toMatchObject({ pathname: '/reading/issues/2026-12-17', search: '?page=40&q=harbour' })
  })

  it('marks the match and shows what the file says as text', async () => {
    server.found = { total: 1, issues: [{ issue: anIssueOf('2026-12-17'), pages: [{ page: 12, line }] }] }
    renderAt('/reading?q=harbour', PAGES)

    const page = await screen.findByRole('link', { name: /^Page 12/ })
    expect(page).toHaveTextContent('The old harbour <b>master</b> retires')
    expect(page.querySelector('mark')).toHaveTextContent('harbour')
    expect(page.querySelector('b')).toBeNull()
  })

  it('marks the found words with the language of their title, and with none where it is not known', async () => {
    const { publication } = anIssueOf('2026-12-17')
    const danish = anIssueOf('2026-12-17', { publication: { ...publication, language: 'da' } })
    server.found = {
      total: 2,
      issues: [{ issue: danish, pages: [{ page: 12, line }] }, { issue: anIssueOf('2026-12-10'), pages: [{ page: 3, line }] }],
    }
    renderAt('/reading?q=harbour', PAGES)

    const language = async (page: RegExp) => (await screen.findByRole('link', { name: page })).querySelector('mark')!.closest('[lang]')
    expect(await language(/^Page 12/)).toHaveAttribute('lang', 'da')
    expect(await language(/^Page 3/)).toHaveAttribute('lang', '')
  })

  it('says how many pages there are when it shows the best of them', async () => {
    server.found = { total: 312, issues: [{ issue: anIssueOf('2026-12-17'), pages: [{ page: 12, line }] }] }
    renderAt('/reading?q=harbour', PAGES)

    expect(await screen.findByText('The best 1 of 312 pages. Add a word to find fewer.')).toBeInTheDocument()
  })

  it('asks the server again when the same words are searched again', async () => {
    const user = userEvent.setup()
    const searches = () => get.mock.calls.filter(([url]) => url === '/api/reading/search').length
    renderAt('/reading?q=harbour', PAGES)
    expect(await screen.findByText(/^No page has these words\./)).toBeInTheDocument()

    server.found = { total: 1, issues: [{ issue: anIssueOf('2026-12-17'), pages: [{ page: 12, line }] }] }
    await user.type(screen.getByRole('textbox', { name: 'Words on the pages' }), '{Enter}')
    expect(await screen.findByRole('link', { name: /^Page 12/ })).toBeInTheDocument()
    expect(searches()).toBe(2)

    // Also after the shelves, where the former answer is still at hand.
    await user.clear(screen.getByRole('textbox', { name: 'Words on the pages' }))
    await user.keyboard('{Enter}')
    await screen.findByRole('region', { name: 'Continue reading' })
    await user.type(screen.getByRole('textbox', { name: 'Words on the pages' }), 'harbour{Enter}')
    expect(await screen.findByRole('link', { name: /^Page 12/ })).toBeInTheDocument()
    expect(searches()).toBe(3)
  })

  it('says so when no page has the words, and returns to the shelves without any', async () => {
    const user = userEvent.setup()
    renderAt('/reading?q=harbour', PAGES)

    expect(await screen.findByText(/^No page has these words\./)).toBeInTheDocument()
    await user.clear(screen.getByRole('textbox', { name: 'Words on the pages' }))
    await user.keyboard('{Enter}')
    expect(await screen.findByRole('region', { name: 'Continue reading' })).toBeInTheDocument()
  })
})

describe('the page of a title', () => {
  it('groups the issues by year, newest first', async () => {
    server.issues = [
      anIssueOf('2027-01-07'),
      anIssueOf('2026-12-17'),
      anIssueOf('2026-12-10'),
      anIssue('special'),
    ]
    renderAt('/reading/publications/harbour', PAGES)

    expect(await screen.findByRole('heading', { name: 'Harbour Weekly', level: 1 })).toBeInTheDocument()
    await screen.findByRole('article', { name: dayName('2027-01-07') })
    expect(screen.getAllByRole('heading', { level: 2 }).map(heading => heading.textContent))
      .toEqual(['2027', '2026', 'Without a year'])
    const ofYear = within(screen.getByRole('region', { name: '2026' }))
    expect(ofYear.getAllByRole('article').map(card => card.getAttribute('aria-label')))
      .toEqual([dayName('2026-12-17'), dayName('2026-12-10')])
  })

  it('needs no heading when no issue has a year', async () => {
    server.issues = [anIssue('special')]
    renderAt('/reading/publications/harbour', PAGES)

    await screen.findByRole('article', { name: 'Harbour Weekly' })
    expect(screen.queryByRole('heading', { level: 2 })).toBeNull()
  })

  it('selects an issue on a click and opens it on Enter', async () => {
    const user = userEvent.setup()
    const { router } = renderAt('/reading/publications/harbour', PAGES)
    const cover = await screen.findByRole('button', { name: `Preview Harbour Weekly, ${dayName('2026-12-17')}` })

    await user.click(cover)
    expect(useSelectionStore.getState()).toMatchObject({ selectedType: 'issue', selectedId: '2026-12-17' })
    expect(cover).toHaveAttribute('aria-pressed', 'true')

    await user.keyboard('{Enter}')
    expect(router.state.location.pathname).toBe('/reading/issues/2026-12-17')
  })

  it('shows the story of a comic below its number, and as its name without one', async () => {
    server.issues = [
      aComic('night', { number: 12, year: 2019, name: 'The Long Night' }),
      aComic('tower', { year: 2019, name: 'The Tower at the End of the World' }),
    ]
    renderAt('/reading/publications/harbour', PAGES)

    const night = within(await screen.findByRole('article', { name: 'No. 12, 2019' }))
    expect(night.getByRole('link', { name: 'No. 12, 2019' })).toHaveAttribute('href', '/reading/issues/night')
    expect(night.getByText('The Long Night')).toBeInTheDocument()
    const tower = within(screen.getByRole('article', { name: 'The Tower at the End of the World' }))
    // A content name has the language of its script, and the words of the app have none.
    expect(tower.getByText('The Tower at the End of the World')).toHaveAttribute('lang')
  })

  it('says on the card of an issue that it was read, and offers the opposite mark', async () => {
    const user = userEvent.setup()
    server.issues = [anIssueOf('2026-12-17')]
    put.mockResolvedValueOnce({ data: { data: READ } }).mockResolvedValueOnce({ data: { data: NOT_BEGUN } })
    renderAt('/reading/publications/harbour', PAGES)
    const name = dayName('2026-12-17')
    const card = await screen.findByRole('article', { name })
    expect(within(card).queryByText('Read')).toBeNull()
    get.mockReturnValue(new Promise(() => undefined))

    await user.click(within(await openMenu(user, card)).getByRole('menuitem', { name: 'Mark as read' }))
    expect(await within(screen.getByRole('article', { name })).findByText('Read')).toBeInTheDocument()
  })

  it('offers to mark a read issue as unread', async () => {
    const user = userEvent.setup()
    server.issues = [anIssueOf('2026-12-17', { reading: READ })]
    put.mockResolvedValue({ data: { data: NOT_BEGUN } })
    renderAt('/reading/publications/harbour', PAGES)
    const card = await screen.findByRole('article', { name: dayName('2026-12-17') })
    get.mockReturnValue(new Promise(() => undefined))

    const menu = within(await openMenu(user, card))
    expect(menu.getAllByRole('menuitem').map(item => item.textContent)).toEqual(['Read again', 'Mark as unread'])
    await user.click(menu.getByRole('menuitem', { name: 'Mark as unread' }))

    await waitFor(() => expect(within(card).queryByText('Read')).toBeNull())
    expect(put).toHaveBeenCalledWith('/api/reading/issues/2026-12-17/read', { read: false })
  })

  it('names what stands in the way of reading an issue', async () => {
    server.issues = [anIssueOf('2026-12-17', { state: 'encrypted' })]
    renderAt('/reading/publications/harbour', PAGES)

    const card = within(await screen.findByRole('article', { name: dayName('2026-12-17') }))
    expect(card.getByText('Protected by a password')).toBeInTheDocument()
  })

  it('says so when the title is gone', async () => {
    renderAt('/reading/publications/unknown', PAGES)

    expect(await screen.findByRole('alert')).toHaveTextContent('This title is no longer in your libraries.')
  })
})

describe('all titles', () => {
  it('asks the server for the titles that a member searches', async () => {
    const user = userEvent.setup()
    const { router } = renderAt('/reading/publications', PAGES)
    await screen.findByRole('article', { name: 'Harbour Weekly' })
    server.publications = []

    await user.type(screen.getByRole('textbox', { name: 'Search titles' }), 'garden{Enter}')

    expect(await screen.findByText('No title has this name.')).toBeInTheDocument()
    expect(router.state.location.search).toBe('?q=garden')
    expect(get).toHaveBeenLastCalledWith('/api/reading/publications', expect.objectContaining({
      params: { page: 1, limit: 50, q: 'garden' },
    }))
  })

  it('goes to the last page when the asked one no longer exists', async () => {
    get.mockImplementation(async (_, config) => {
      const { page } = config?.params as { page: number }
      return { data: pageOf([aPublication()], { current_page: page, last_page: 2 }) }
    })
    const { router } = renderAt('/reading/publications?page=9', PAGES)

    await screen.findByRole('article', { name: 'Harbour Weekly' })
    expect(router.state.location.search).toBe('?page=2')
  })
})
