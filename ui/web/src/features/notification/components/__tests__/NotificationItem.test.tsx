import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { EpisodePage } from '@/features/podcasts/pages/EpisodePage'
import { ShowPage } from '@/features/podcasts/pages/ShowPage'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { Toaster } from '@/shared/components/ui/sonner'
import { refusedWith, renderAt } from '../../../../../tests/pages'
import type { NotificationItem as NotificationItemData } from '../../api/notification-api'
import { useNotificationStore } from '../../stores/notification-store'
import { NotificationItem } from '../NotificationItem'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn() },
  customInstance: vi.fn(async () => ({ data: [] })),
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)

/** A message about one new episode of a show. */
function aMessage(changes: Partial<NotificationItemData> = {}): NotificationItemData {
  return {
    publicId: 'message',
    category: 'podcasts',
    eventType: 'podcast.new_episodes',
    title: 'Tea with Ghita Nørby',
    body: 'The old pier',
    parameters: null,
    party: null,
    podcast: { show: 'tea', episode: 'old-pier' },
    isRead: false,
    createdAt: '2026-12-31T18:00:00Z',
    ...changes,
  }
}

function open(message: NotificationItemData) {
  return renderAt('/', [
    { path: '/', element: <><NotificationItem notification={message} /><Toaster /></> },
    { path: '/podcasts/shows/:showId', element: <ShowPage /> },
    { path: '/podcasts/episodes/:episodeId', element: <EpisodePage /> },
    { path: '*', element: <p>Another page</p> },
  ])
}

beforeEach(() => {
  get.mockRejectedValue(refusedWith(404, 'Not found'))
  patch.mockResolvedValue({ data: { data: aMessage({ isRead: true }) } })
  useNotificationStore.getState().resetForPrincipal()
  useNotificationStore.getState().setPopoutOpen(true)
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
  useAuthStore.setState({ user: null })
})

function signInWith(...roles: string[]) {
  useAuthStore.setState({ user: { publicId: 'ghita', email: 'ghita@baander.app', name: 'Ghita Nørby', roles } })
}

describe('a message about new episodes', () => {
  it.each([
    ['the episode', { show: 'tea', episode: 'old-pier' }, '/podcasts/episodes/old-pier', 'This episode is no longer in your libraries.'],
    ['the show of several', { show: 'tea', episode: null }, '/podcasts/shows/tea', 'This show is no longer in your libraries.'],
  ])('is marked as read and opens %s, whose page says when it is gone', async (_, podcast, page, gone) => {
    const { router } = open(aMessage({ podcast }))

    await userEvent.click(screen.getByRole('button', { name: /^Tea with Ghita Nørby/ }))

    expect(await screen.findByRole('alert')).toHaveTextContent(gone)
    expect(router.state.location.pathname).toBe(page)
    expect(patch.mock.calls).toEqual([['/api/notifications/message/read']])
    expect(useNotificationStore.getState().isPopoutOpen).toBe(false)
  })

  it('stays where it is while it cannot be marked as read', async () => {
    patch.mockRejectedValue(refusedWith(503, 'Not now'))
    const { router } = open(aMessage())

    await userEvent.click(screen.getByRole('button'))

    expect(await screen.findByText('Could not mark notification as read. Try again.')).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/')
  })
})

const SCAN = { category: 'background_jobs', eventType: 'library.scan_completed' } as const
const PASSKEY = { category: 'security', eventType: 'security.passkey_deleted' } as const

describe('a message of any kind', () => {
  it.each<[string, string, Partial<NotificationItemData>, string]>([
    ['Library scan completed', 'ROLE_ADMIN', SCAN, '/admin/library'],
    ['Passkey removed', 'ROLE_SUPER_ADMIN', PASSKEY, '/admin/security'],
    // Its page has the whole text, which the list cuts after two lines.
    ['Library scan completed', 'ROLE_USER', SCAN, '/notifications/message'],
    ['Passkey removed', 'ROLE_USER', PASSKEY, '/notifications/message'],
    ['Party invitation', 'ROLE_USER', { category: 'party', eventType: 'party.invited', party: 'jam' }, '/party/jam'],
  ])('shows its text below its title, as %s, and opens its page for %s', async (title, role, changes, page) => {
    signInWith(role)
    const { router } = open(aMessage({ title, body: 'What happened.', podcast: null, isRead: true, ...changes }))
    const item = screen.getByRole('button', { name: new RegExp(`^${title} What happened\\. `) })

    await userEvent.click(item)

    await waitFor(() => expect(router.state.location.pathname).toBe(page))
    expect(patch).not.toHaveBeenCalled()
  })

  it.each([null, ''])('has no empty line for a text that is %j', (body) => {
    open(aMessage({ body }))

    expect(screen.getByRole('button').querySelectorAll('p')).toHaveLength(2)
  })
})
