import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { Toaster } from '@/shared/components/ui/sonner'
import { noticesGone } from '../../../../../tests/notices'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import { anEpisode, aShow, showDetails, subscriptionsOf } from '../../__tests__/fixtures'
import type { Episode, Show, ShowDetail, Subscriptions } from '../../api/types'
import { PodcastsHomePage } from '../PodcastsHomePage'
import { ShowPage } from '../ShowPage'
import { ShowsPage } from '../ShowsPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
  customInstance: vi.fn(async () => ({ data: [] })),
}))
vi.mock('@/features/player/services/spoken-controls', () => ({ playSpokenItem: vi.fn(), spokenControls: {} }))

const get = vi.mocked(AXIOS_INSTANCE.get)
const post = vi.mocked(AXIOS_INSTANCE.post)
const end = vi.mocked(AXIOS_INSTANCE.delete)
const initialAuth = useAuthStore.getState()

const ADDRESS = 'https://media.baander.app/harbour-talk.xml'
const TWO_LIBRARIES = [
  { publicId: 'shelf', name: 'Family podcasts' },
  { publicId: 'study', name: 'Podcasts of Ove Sprogøe' },
]

const server: { subscriptions: Subscriptions; episodes: Episode[]; shows: Show[]; show: ShowDetail | null } = {
  subscriptions: subscriptionsOf(),
  episodes: [],
  shows: [],
  show: null,
}

const PAGES = [
  { path: '/podcasts', element: <main><PodcastsHomePage /></main> },
  { path: '/podcasts/shows', element: <main><ShowsPage /></main> },
  { path: '/podcasts/shows/:showId', element: <><main><ShowPage /></main><Toaster /></> },
  { path: '/admin/library', element: <h1>Library</h1> },
]

async function answer(url: string) {
  if (url === '/api/podcasts/subscriptions') return { data: server.subscriptions }
  if (url === '/api/podcasts/shows') return pageOf(server.shows)
  if (url.endsWith('/episodes')) return pageOf(url.startsWith('/api/user/') ? [] : server.episodes)
  if (server.show) return { data: server.show }
  throw refusedWith(404, 'Not found')
}

function signIn(...roles: string[]) {
  useAuthStore.setState({ user: { publicId: 'ghita', roles } as unknown as typeof initialAuth.user })
}

beforeAll(() => {
  // Radix menus use pointer capture and scrolling, which jsdom lacks.
  Element.prototype.hasPointerCapture = () => false
  Element.prototype.releasePointerCapture = () => undefined
  Element.prototype.scrollIntoView = () => undefined
})

beforeEach(() => {
  Object.assign(server, {
    subscriptions: subscriptionsOf(),
    episodes: [anEpisode()],
    shows: [aShow()],
    show: showDetails({ feed: { isOwn: true, unansweredSince: null } }),
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  signIn('ROLE_USER')
})

afterEach(async () => {
  await noticesGone()
  cleanup()
  vi.resetAllMocks()
  useAuthStore.setState(initialAuth, true)
})

describe('the button to subscribe', () => {
  it('stands in the header of Podcasts, as a word', async () => {
    renderAt('/podcasts', PAGES)
    const button = await screen.findByRole('button', { name: 'Subscribe' })

    expect(button.closest('header')).toContainElement(screen.getByRole('heading', { name: 'Podcasts' }))
    expect(button.querySelector('svg')).toBeNull()
  })

  it.each([
    ['a guest or a member without the right', { maySubscribe: false }],
    ['a member without a library that the server keeps', { libraries: [] }],
  ])('is not there for %s', async (_, changes) => {
    server.subscriptions = subscriptionsOf(changes)
    renderAt('/podcasts', PAGES)
    await screen.findByRole('listitem')
    await waitFor(() => expect(get).toHaveBeenCalledWith('/api/podcasts/subscriptions', expect.anything()))

    expect(screen.queryByRole('button', { name: 'Subscribe' })).toBeNull()
  })
})

describe('a page without podcasts', () => {
  beforeEach(() => Object.assign(server, { episodes: [], shows: [] }))

  it.each(['/podcasts', '/podcasts/shows'])('asks for the first address at %s, with one button', async (address) => {
    const user = userEvent.setup()
    renderAt(address, PAGES)
    expect(await screen.findByText(/Subscribe to a podcast with its address\.$/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Subscribe' }))
    expect(await screen.findByRole('dialog', { name: 'Subscribe to a podcast' })).toBeInTheDocument()
  })

  it('leads an administrator to where the library is created that is missing', async () => {
    signIn('ROLE_USER', 'ROLE_ADMIN')
    server.subscriptions = subscriptionsOf({ libraries: [] })
    renderAt('/podcasts', PAGES)

    expect(await screen.findByText(/needs a podcast library that Bånder keeps itself\.$/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Create a library' })).toHaveAttribute('href', '/admin/library')
  })

  it.each([
    [{ libraries: [] }, /An administrator can create a podcast library that Bånder keeps itself\.$/],
    [{ maySubscribe: false }, /Your account may not subscribe to podcasts\.$/],
  ])('tells a member what is in the way: %o', async (changes, sentence) => {
    server.subscriptions = subscriptionsOf(changes)
    renderAt('/podcasts', PAGES)

    expect(await screen.findByText(sentence)).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Create a library' })).toBeNull()
  })
})

describe('subscribing', () => {
  async function openDialog() {
    const user = userEvent.setup()
    const { router, client } = renderAt('/podcasts', PAGES)
    const opener = await screen.findByRole('button', { name: 'Subscribe' })
    opener.focus()
    await user.keyboard('{Enter}')
    const dialog = within(await screen.findByRole('dialog', { name: 'Subscribe to a podcast' }))

    return { user, router, client, opener, dialog, field: dialog.getByRole('textbox', { name: 'Address of the podcast' }) }
  }

  it.each([
    ['a new podcast', 201],
    ['one that the library has already', 200],
  ])('opens the show of %s with the keyboard alone', async (_, status) => {
    post.mockResolvedValue({ status, data: { data: { show: 'harbour-talk' } } })
    const { user, router, field } = await openDialog()
    expect(field).toHaveFocus()
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription('Everybody who can open Family podcasts will see this podcast.')
    await user.keyboard(` ${ADDRESS} {Enter}`)

    const heading = await screen.findByRole('heading', { name: 'Harbour Talk' })
    expect(router.state.location.pathname).toBe('/podcasts/shows/harbour-talk')
    expect(screen.queryByRole('dialog')).toBeNull()
    await waitFor(() => expect(heading).toHaveFocus())
    expect(post).toHaveBeenCalledExactlyOnceWith('/api/podcasts/subscriptions', { address: ADDRESS, library: 'shelf' })
  })

  it('stays open when the empty page fills, and opens the show once the server has answered', async () => {
    Object.assign(server, { episodes: [], shows: [] })
    let resolve: (response: unknown) => void = () => undefined
    post.mockReturnValue(new Promise((done) => { resolve = done }))
    const { user, client, router, field } = await openDialog()
    await user.keyboard(`${ADDRESS}{Enter}`)
    Object.assign(server, { episodes: [anEpisode()], shows: [aShow()] })
    await act(() => client.invalidateQueries())
    expect(await screen.findByText('The old pier')).toBeInTheDocument()
    expect(field).toHaveValue(ADDRESS)
    resolve({ status: 201, data: { data: { show: 'harbour-talk' } } })

    await screen.findByRole('heading', { name: 'Harbour Talk' })
    expect(router.state.location.pathname).toBe('/podcasts/shows/harbour-talk')
  })

  it('shows a refusal at the field, where what was typed stays', async () => {
    const sentence = 'There is no podcast at this address. Look for a link named RSS on its page.'
    post.mockRejectedValue(refusedWith(422, sentence))
    const { user, router, dialog, field } = await openDialog()
    await user.type(field, ADDRESS)
    await user.click(dialog.getByRole('button', { name: 'Subscribe' }))

    expect(await dialog.findByRole('alert')).toHaveTextContent(sentence)
    expect(field).toHaveValue(ADDRESS)
    expect(field).toBeInvalid()
    expect(field).toHaveAccessibleDescription(sentence)
    expect(field).toHaveFocus()
    expect(router.state.location.pathname).toBe('/podcasts')

    await user.keyboard('2')
    expect(dialog.queryByRole('alert')).toBeNull()
    expect(field).toBeValid()
  })

  it.each([
    ['too many attempts', refusedWith(429, 'Too many attempts to subscribe. Please try again in a minute.'), /^Too many attempts/],
    ['a lost connection', new Error('offline'), /^Bånder does not answer/],
  ])('explains %s', async (_, refusal, sentence) => {
    post.mockRejectedValue(refusal)
    const { user, dialog } = await openDialog()
    await user.keyboard(`${ADDRESS}{Enter}`)

    expect(await dialog.findByRole('alert')).toHaveTextContent(sentence)
  })

  it('asks once, and stays open until the server has answered', async () => {
    post.mockReturnValue(new Promise(() => undefined))
    const { user, dialog } = await openDialog()
    await user.keyboard(`${ADDRESS}{Enter}{Enter}{Escape}`)

    expect(dialog.getByRole('button', { name: 'Subscribing…' })).toBeDisabled()
    expect(dialog.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    expect(post).toHaveBeenCalledOnce()
  })

  it('gives the focus back when it is cancelled', async () => {
    const { user, opener, dialog } = await openDialog()
    expect(dialog.getByRole('button', { name: 'Subscribe' })).toBeDisabled()
    await user.click(dialog.getByRole('button', { name: 'Cancel' }))

    await waitFor(() => expect(opener).toHaveFocus())
    expect(post).not.toHaveBeenCalled()
  })

  it('asks for the library when there are several, and says who will see the podcast there', async () => {
    server.subscriptions = subscriptionsOf({ libraries: TWO_LIBRARIES })
    post.mockResolvedValue({ data: { data: { show: 'harbour-talk' } } })
    const { user, dialog, field } = await openDialog()
    await user.type(field, ADDRESS)
    await user.click(dialog.getByRole('combobox', { name: 'Library' }))
    await user.click(await screen.findByRole('option', { name: 'Podcasts of Ove Sprogøe' }))

    expect(screen.getByRole('dialog'))
      .toHaveAccessibleDescription('Everybody who can open Podcasts of Ove Sprogøe will see this podcast.')
    await user.click(dialog.getByRole('button', { name: 'Subscribe' }))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/podcasts/subscriptions', { address: ADDRESS, library: 'study' }))
  })

  it('has no choice of one library', async () => {
    const { dialog } = await openDialog()

    expect(dialog.queryByRole('combobox')).toBeNull()
  })
})

describe('the page of a show from a feed', () => {
  const open = async () => {
    const { router } = renderAt('/podcasts/shows/harbour-talk', PAGES)
    await screen.findByRole('heading', { name: 'Harbour Talk' })

    return router
  }

  async function askToEnd() {
    const user = userEvent.setup()
    const router = await open()
    const opener = screen.getByRole('button', { name: 'More' })
    await user.click(opener)
    await user.click(await screen.findByRole('menuitem', { name: 'End subscription' }))

    return { user, router, opener, question: within(await screen.findByRole('dialog', { name: 'End the subscription to Harbour Talk?' })) }
  }

  it('says since when its feed has not answered, and nothing while it does', async () => {
    server.show = showDetails({ feed: { isOwn: false, unansweredSince: new Date(new Date().getFullYear(), 0, 1, 12).toISOString() } })
    await open()
    expect(screen.getByText(/^Not reached since /)).toBeInTheDocument()
    cleanup()

    server.show = showDetails({ feed: { isOwn: false, unansweredSince: null } })
    await open()
    expect(screen.queryByText(/^Not reached/)).toBeNull()
  })

  it('asks before the subscription ends, and says what goes with it', async () => {
    const { user, router, opener, question } = await askToEnd()
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(
      "The podcast goes for everybody who can open Family podcasts, with its episodes, their files and everybody's places in them.",
    )
    await user.click(question.getByRole('button', { name: 'Keep it' }))

    await waitFor(() => expect(opener).toHaveFocus())
    expect(end).not.toHaveBeenCalled()
    expect(router.state.location.pathname).toBe('/podcasts/shows/harbour-talk')
  })

  it('leads back to Podcasts once the subscription has ended', async () => {
    end.mockImplementation(async () => {
      Object.assign(server, { show: null, shows: [], episodes: [] })
      return { status: 204 }
    })
    const { user, router, question } = await askToEnd()
    await user.click(question.getByRole('button', { name: 'End subscription' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/podcasts'))
    expect(end).toHaveBeenCalledExactlyOnceWith('/api/podcasts/shows/harbour-talk/subscription')
    expect(await screen.findByText(/Subscribe to a podcast with its address\.$/)).toBeInTheDocument()
  })

  it('stays when the subscription could not be ended, and says why', async () => {
    end.mockRejectedValue(refusedWith(422, 'Somebody else subscribed to this podcast. They or an administrator can end it.'))
    const { user, router, question } = await askToEnd()
    await user.click(question.getByRole('button', { name: 'End subscription' }))

    expect(await screen.findByText(/^Somebody else subscribed to this podcast/)).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/podcasts/shows/harbour-talk')
  })

  it.each<[string, ShowDetail['feed'], string[], boolean]>([
    ['the member who subscribed', { isOwn: true, unansweredSince: null }, ['ROLE_USER'], true],
    ['an administrator', { isOwn: false, unansweredSince: null }, ['ROLE_USER', 'ROLE_ADMIN'], true],
    ['another member', { isOwn: false, unansweredSince: null }, ['ROLE_USER'], false],
    ['an administrator for a show from a folder', null, ['ROLE_USER', 'ROLE_ADMIN'], false],
  ])('offers %s the end of the subscription, or not', async (_, feed, roles, isOffered) => {
    signIn(...roles)
    server.show = showDetails({ feed })
    await open()

    expect(screen.queryAllByRole('button', { name: 'More' })).toHaveLength(isOffered ? 1 : 0)
  })
})
