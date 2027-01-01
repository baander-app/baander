import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AxiosRequestConfig } from 'axios'
import { Toaster } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { noticesGone } from '../../../../../tests/notices'
import {
  aComic,
  anIssue,
  anIssueOf,
  aPublication,
  begun,
  dayName,
  pageOf,
  READ,
  refusedWith,
  renderAt,
} from '../../__tests__/fixtures'
import type { IssueSummary, Publication, ReadTogether } from '../../api/types'
import { readingKeys } from '../../query-keys'
import { PublicationPage } from '../PublicationPage'
import { PublicationsPage } from '../PublicationsPage'
import { ReadingHomePage } from '../ReadingHomePage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const post = vi.mocked(AXIOS_INSTANCE.post)
const remove = vi.mocked(AXIOS_INSTANCE.delete)

const TITLE = '/reading/publications/harbour'
const READ_PATH = '/api/reading/publications/harbour/read'
const LOVE_PATH = '/api/user/publications/loved/harbour'
const READ_AT = '2026-12-31T10:15:30.123456+00:00'

/** What the server knows of the title. Every answer is made from it. */
const server: { issues: IssueSummary[]; loved: boolean } = { issues: [], loved: false }

const unread = () => server.issues.filter(({ reading }) => reading.readAt === null)
const started = () => unread().filter(({ reading }) => reading.page !== null)

function title(): Publication {
  return aPublication({
    issueCount: server.issues.length,
    unreadCount: unread().length,
    startedCount: started().length,
    loved: server.loved,
    latestIssue: server.issues[0],
  })
}

async function answer(url: string, config?: AxiosRequestConfig) {
  if (url === '/api/reading/publications') return pageOf([title()])
  if (url === '/api/reading/publications/harbour') return { data: title() }
  // The home of Reading asks for a few, and the page of a title for all that the server tells.
  if (url === '/api/user/continue-reading' && (config?.params as { limit: number }).limit === 100) {
    const elsewhere = anIssue('elsewhere', { reading: begun(40) })

    return pageOf([{ ...elsewhere, publication: { ...elsewhere.publication, publicId: 'ferry' } }, ...started()])
  }
  if (url !== '/api/reading/publications/harbour/issues') return pageOf([])

  const { sort, unread: unreadOnly } = config?.params as { sort?: string; unread?: boolean }
  const listed = unreadOnly ? unread() : server.issues

  return pageOf(sort === 'date_asc' ? listed.toReversed() : listed)
}

function readAll(): ReadTogether {
  const read = {
    readAt: READ_AT,
    issues: unread().length,
    places: started().map(({ publicId, reading }) => ({ issue: publicId, page: reading.page! })),
  }
  server.issues = server.issues.map(issue => issue.reading.readAt ? issue : { ...issue, reading: { ...READ, readAt: READ_AT } })

  return read
}

function readAgain({ places }: ReadTogether) {
  const together = server.issues.filter(({ reading }) => reading.readAt === READ_AT)
  const page = (id: string) => places.find(({ issue }) => issue === id)?.page
  server.issues = server.issues.map(issue => (
    together.includes(issue) ? { ...issue, reading: begun(page(issue.publicId)!) } : issue
  ))

  return { issues: together.length }
}

/** The part of the application that a heading is looked for in. */
const inMain = (page: React.ReactNode) => <><main>{page}</main><Toaster /></>

const open = (address = TITLE) => renderAt(address, [
  { path: '/reading', element: inMain(<ReadingHomePage />) },
  { path: '/reading/publications', element: inMain(<PublicationsPage />) },
  { path: '/reading/publications/:publicationId', element: inMain(<PublicationPage />) },
])

const cards = () => screen.getAllByRole('article').map(card => card.getAttribute('aria-label'))
const button = (name: string) => screen.findByRole('button', { name })

async function openMenu(card: HTMLElement) {
  await userEvent.pointer({ keys: '[MouseRight]', target: card })

  return within(await screen.findByRole('menu'))
}

beforeEach(() => {
  vi.resetAllMocks()
  Object.assign(server, {
    loved: false,
    issues: [
      anIssueOf('2027-01-07'),
      anIssueOf('2026-12-17', { reading: begun(12) }),
      anIssueOf('2026-12-10', { reading: READ }),
      anIssue('special', { reading: begun(3) }),
    ],
  })
  get.mockImplementation(async (url, config) => ({ data: await answer(url, config) }))
  // jsdom has no pointer capture, which a notice takes when it is pressed.
  HTMLElement.prototype.setPointerCapture = () => undefined
})

afterEach(noticesGone)

describe('going on with a title', () => {
  const asked = () => get.mock.calls.filter(([url]) => url === '/api/user/continue-reading')

  it('leads to the issue that was read last, at its page', async () => {
    open()
    const link = await screen.findByRole('link', { name: `Continue ${dayName('2026-12-17')}, page 12` })
    expect(link).toHaveAttribute('href', '/reading/issues/2026-12-17')
    expect(asked()).toHaveLength(1)
  })

  it('is not offered where nothing was begun, and asks for nothing then', async () => {
    server.issues = [anIssueOf('2027-01-07'), anIssueOf('2026-12-10', { reading: READ })]
    open()
    await waitFor(() => expect(cards()).toHaveLength(2))
    expect(screen.queryByRole('link', { name: /^Continue/ })).toBeNull()
    expect(asked()).toHaveLength(0)
  })
})

describe('the order of the issues', () => {
  it('turns round with the years, and begins at the first page', async () => {
    const { router } = open(`${TITLE}?page=2&unread=true`)
    await userEvent.click(await button('Newest first'))
    await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }))

    await waitFor(() => expect(screen.getAllByRole('heading', { level: 2 }).map(({ textContent }) => textContent))
      .toEqual(['Without a year', '2026', '2027']))
    expect(router.state.location.search).toBe('?unread=true&sort=date_asc')
    expect(get).toHaveBeenLastCalledWith('/api/reading/publications/harbour/issues', expect.objectContaining({
      params: { page: 1, limit: 50, sort: 'date_asc', unread: true },
    }))
  })

  it('needs no word in the address for the usual one', async () => {
    const { router } = open(`${TITLE}?sort=date_asc`)
    await userEvent.click(await button('Oldest first'))
    await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Newest first' }))

    await button('Newest first')
    expect(router.state.location.search).toBe('')
  })
})

describe('the order of the comics', () => {
  const COMICS = [3, 2, 1].map(number => aComic(`comic-${number}`, { number, year: 2019 }))
  const lastAsked = () => get.mock.calls.filter(([url]) => url.endsWith('/issues')).at(-1)?.[1]?.params as object
  const firstIs = (number: number) => waitFor(() => expect(cards()[0]).toBe(`No. ${number}, 2019`))

  beforeEach(() => { server.issues = COMICS })

  it('begins with the first one, which needs no word in the address', async () => {
    const { router } = open()
    await firstIs(1)
    expect(router.state.location.search).toBe('')
    expect(await button('Oldest first')).toBeVisible()

    await userEvent.click(await button('Oldest first'))
    await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Newest first' }))
    await firstIs(3)
    expect(router.state.location.search).toBe('?sort=date_desc')

    await userEvent.click(await button('Newest first'))
    await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }))
    await firstIs(1)
    expect(router.state.location.search).toBe('')
  })

  it('is what the address says, also after a reload', async () => {
    open(`${TITLE}?sort=date_desc`)
    await firstIs(3)
    expect(await button('Newest first')).toBeVisible()
    expect(lastAsked()).not.toHaveProperty('sort')
  })

  it('never shows them in the order of a magazine while the title is on its way', async () => {
    let give = () => {}
    const gate = new Promise<void>(resolve => { give = resolve })
    get.mockImplementation(async (url, config) => {
      if (url === '/api/reading/publications/harbour') await gate
      return { data: await answer(url, config) }
    })
    const { client } = open()
    await waitFor(() => expect(client.getQueryState(readingKeys.issues('harbour', { page: 1, limit: 50 }))?.status).toBe('success'))
    await act(() => new Promise(resolve => { setTimeout(resolve, 20) }))
    expect(screen.queryAllByRole('article')).toEqual([])
    expect(screen.getByRole('status', { name: 'Loading issues' })).toBeInTheDocument()
    give()
    await firstIs(1)
  })
})

describe('the filter for unread issues', () => {
  it('leaves out what is read, and Back brings it again', async () => {
    const { router } = open()
    const filter = await button('Unread')
    expect(filter).toHaveAttribute('aria-pressed', 'false')
    await screen.findByRole('article', { name: dayName('2026-12-10') })

    await userEvent.click(filter)

    expect(filter).toHaveAttribute('aria-pressed', 'true')
    await screen.findByRole('article', { name: dayName('2026-12-17') })
    expect(cards()).toEqual([dayName('2027-01-07'), dayName('2026-12-17'), 'Harbour Weekly'])
    expect(router.state.location.search).toBe('?unread=true')

    await router.navigate(-1)
    expect(await screen.findByRole('article', { name: dayName('2026-12-10') })).toBeInTheDocument()
  })

  it('leads the focus to the next issue when one is marked as read and goes', async () => {
    put.mockImplementation(async () => {
      server.issues[1] = { ...server.issues[1], reading: READ }
      return { data: { data: READ } }
    })
    open(`${TITLE}?unread=true`)
    const menu = await openMenu(await screen.findByRole('article', { name: dayName('2026-12-17') }))
    await userEvent.click(menu.getByRole('menuitem', { name: 'Mark as read' }))

    await waitFor(() => expect(cards()).toEqual([dayName('2027-01-07'), 'Harbour Weekly']))
    expect(screen.getByRole('button', { name: 'Preview Harbour Weekly' })).toHaveFocus()
  })

  it('says so when everything is read, and shows all issues again', async () => {
    readAll()
    const { router } = open(`${TITLE}?unread=true`)

    expect(await screen.findByText('You have read all issues of this title.')).toBeVisible()
    await userEvent.click(await button('Show all issues'))

    expect(await screen.findAllByRole('article')).toHaveLength(4)
    expect(router.state.location.search).toBe('')
    expect(await button('Unread')).toHaveFocus()
  })
})

describe('marking all issues of a title as read', () => {
  const dialog = async () => within(await screen.findByRole('dialog'))

  it('asks first and says what goes, and marks nothing on Cancel', async () => {
    open()
    await userEvent.click(await button('Mark all as read'))

    const question = await dialog()
    expect(question.getByRole('heading', { name: 'Mark 3 issues as read?' })).toBeVisible()
    expect(question.getByText('You lose your place in 2 of them.')).toBeVisible()
    await userEvent.click(question.getByRole('button', { name: 'Cancel' }))

    expect(put).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Mark all as read' })).toHaveFocus())
  })

  it('says nothing about places when none is lost', async () => {
    server.issues = [anIssueOf('2026-12-17')]
    open()
    await userEvent.click(await button('Mark all as read'))

    const asked = await screen.findByRole('dialog', { name: 'Mark 1 issue as read?' })
    expect(asked).not.toHaveTextContent('You lose')
    expect(asked).not.toHaveAttribute('aria-describedby')
  })

  it('marks them in one step, and Undo sends the answer back as it was', async () => {
    let answered: ReadTogether | null = null
    put.mockImplementation(async () => {
      answered = readAll()
      return { data: { data: answered } }
    })
    post.mockImplementation(async (_, read) => ({ data: { data: readAgain(read as ReadTogether) } }))
    server.issues[0] = { ...server.issues[0], reading: begun(5) }
    open()
    await userEvent.click(await button('Mark all as read'))
    await userEvent.click((await dialog()).getByRole('button', { name: 'Mark as read' }))

    expect(await screen.findByText('3 issues were marked as read')).toBeVisible()
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Mark all as read' })).toBeNull())
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus()
    expect(put).toHaveBeenCalledExactlyOnceWith(READ_PATH)

    await userEvent.click(await button('Undo'))

    expect(await screen.findByText('3 issues are unread again')).toBeVisible()
    expect(post).toHaveBeenCalledExactlyOnceWith(`${READ_PATH}/undo`, answered)
    expect(await screen.findByText('Page 12 of 64')).toBeVisible()
    expect(await button('Mark all as read')).toBeVisible()
  })

  it('keeps the way back of the first step when a second one finds nothing', async () => {
    put.mockResolvedValueOnce({ data: { data: { readAt: READ_AT, issues: 3, places: [] } } })
      .mockResolvedValueOnce({ data: { data: { readAt: '2026-12-31T10:15:40.000001+00:00', issues: 0, places: [] } } })
    open()
    for (const notice of ['3 issues were marked as read', 'All issues are read already.']) {
      await userEvent.click(await button('Mark all as read'))
      await userEvent.click((await dialog()).getByRole('button', { name: 'Mark as read' }))
      expect(await screen.findByText(notice)).toBeVisible()
    }

    post.mockResolvedValue({ data: { data: { issues: 3 } } })
    await userEvent.click(await button('Undo'))
    expect(post).toHaveBeenCalledExactlyOnceWith(`${READ_PATH}/undo`, { readAt: READ_AT, issues: 3, places: [] })
  })

  it('says when it failed, and reads what became of the issues', async () => {
    put.mockImplementation(async () => {
      readAll()
      throw refusedWith(500, 'The answer was lost')
    })
    open()
    await userEvent.click(await button('Mark all as read'))
    await userEvent.click((await dialog()).getByRole('button', { name: 'Mark as read' }))

    expect(await screen.findByText('Could not mark the issues as read. Try again.')).toBeVisible()
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Mark all as read' })).toBeNull())
  })

  it('keeps the answer for another try when Undo fails', async () => {
    const answered = { readAt: READ_AT, issues: 3, places: [{ issue: 'special', page: 3 }] }
    put.mockResolvedValue({ data: { data: answered } })
    post.mockRejectedValueOnce(refusedWith(500, 'Not now')).mockResolvedValueOnce({ data: { data: { issues: 1 } } })
    open()
    await userEvent.click(await button('Mark all as read'))
    await userEvent.click((await dialog()).getByRole('button', { name: 'Mark as read' }))
    await userEvent.click(await button('Undo'))

    expect(await screen.findByText('Could not mark the issues as unread again.')).toBeVisible()
    await userEvent.click(await button('Try again'))

    expect(await screen.findByText('1 issue is unread again')).toBeVisible()
    expect(post.mock.calls.map(([, sent]) => sent)).toEqual([answered, answered])
  })

  it('closes the question for good when another device has read everything meanwhile', async () => {
    const { client } = open()
    await userEvent.click(await button('Mark all as read'))
    await dialog()

    readAll()
    await client.invalidateQueries()
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())

    server.issues = [anIssueOf('2027-01-14'), ...server.issues]
    await client.invalidateQueries()
    expect(await button('Mark all as read')).toBeVisible()
    expect(screen.queryByRole('dialog')).toBeNull()
  })
})

describe('a title that the member loves', () => {
  beforeEach(() => {
    const answered = (loved: boolean) => async () => {
      server.loved = loved
      return { data: { data: { publicationPublicId: 'harbour', favorited: loved } } }
    }
    put.mockImplementation(answered(true))
    remove.mockImplementation(answered(false))
  })

  it('is set and taken back on its page', async () => {
    open()
    const favorite = await button('Favorite')
    expect(favorite).toHaveAttribute('aria-pressed', 'false')

    await userEvent.click(favorite)
    await waitFor(() => expect(favorite).toHaveAttribute('aria-pressed', 'true'))
    expect(put).toHaveBeenCalledExactlyOnceWith(LOVE_PATH)

    await waitFor(() => expect(favorite).toBeEnabled())
    await userEvent.click(favorite)
    await waitFor(() => expect(favorite).toHaveAttribute('aria-pressed', 'false'))
    expect(remove).toHaveBeenCalledExactlyOnceWith(LOVE_PATH)
  })

  it('is set in its menu, which also marks all issues as read', async () => {
    open('/reading')
    const card = await screen.findByRole('article', { name: 'Harbour Weekly' })
    const menu = await openMenu(card)
    expect(menu.getAllByRole('menuitem').map(({ textContent }) => textContent))
      .toEqual(['Open', 'Add to Favorites', 'Mark all as read'])
    await userEvent.click(menu.getByRole('menuitem', { name: 'Add to Favorites' }))
    await waitFor(() => expect(server.loved).toBe(true))

    await waitFor(async () => {
      expect((await openMenu(card)).getByRole('menuitem', { name: 'Remove from Favorites' })).toBeVisible()
    })
    await userEvent.click(screen.getByRole('menuitem', { name: 'Mark all as read' }))
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => (
      expect(screen.getByRole('button', { name: 'Preview the newest issue of Harbour Weekly' })).toHaveFocus()
    ))
  })

  it('has no way to mark anything as read when everything is', async () => {
    server.issues = [anIssueOf('2026-12-17', { reading: READ })]
    open('/reading')
    const menu = await openMenu(await screen.findByRole('article', { name: 'Harbour Weekly' }))
    expect(menu.queryByRole('menuitem', { name: 'Mark all as read' })).toBeNull()
  })

  it('stays as it was when the server refuses', async () => {
    put.mockRejectedValue(refusedWith(500, 'Not now'))
    open()
    const favorite = await button('Favorite')
    await userEvent.click(favorite)

    expect(await screen.findByText('Could not update Favorites. Try again.')).toBeVisible()
    expect(favorite).toHaveAttribute('aria-pressed', 'false')
  })

  it('stands first on the home of Reading, and changes nothing in the list of all titles', async () => {
    const asked = () => get.mock.calls.findLast(([url]) => url === '/api/reading/publications')?.[1]?.params
    const { router } = open('/reading')
    await screen.findByRole('article', { name: 'Harbour Weekly' })
    expect(asked()).toEqual({ page: 1, limit: 24, sort: 'loved_desc' })

    await router.navigate('/reading/publications')
    await screen.findByRole('heading', { name: 'All titles' })
    await waitFor(() => expect(asked()).toEqual({ page: 1, limit: 50 }))
  })
})
