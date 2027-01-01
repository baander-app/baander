import { cleanup, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { formatDateTime } from '@/shared/utils/format-date-time'
import { refusedWith, renderAt } from '../../../../../tests/pages'
import type { NotificationItem } from '../../api/notification-api'
import { unreadCountKey } from '../../hooks/use-notifications'
import { useNotificationStore } from '../../stores/notification-store'
import { NotificationPage } from '../NotificationPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn() },
  customInstance: vi.fn(async () => ({ data: [] })),
}))

const patch = vi.mocked(AXIOS_INSTANCE.patch)

const SCAN: NotificationItem = {
  publicId: 'scan',
  category: 'background_jobs',
  eventType: 'library.scan_completed',
  title: 'Library scan completed',
  body: 'Scan completed: 1204 files discovered, 1198 processed.',
  parameters: null,
  party: null,
  podcast: null,
  isRead: true,
  createdAt: '2026-12-31T18:00:00Z',
}

function open(answer: NotificationItem | Error) {
  if (answer instanceof Error) patch.mockRejectedValue(answer)
  else patch.mockResolvedValue({ data: { data: answer } })

  return renderAt('/notifications/scan', [
    { path: '/notifications/:notificationId', element: <NotificationPage /> },
    { path: '*', element: <p>Another page</p> },
  ])
}

function signInWith(...roles: string[]) {
  useAuthStore.setState({ user: { publicId: 'ghita', email: 'ghita@baander.app', name: 'Ghita Nørby', roles } })
}

beforeEach(() => signInWith('ROLE_USER'))

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
  useAuthStore.setState({ user: null })
  useNotificationStore.getState().resetForPrincipal()
})

describe('the page of a notification', () => {
  it('marks it as read and goes on to its subject, without a step back to itself', async () => {
    const { router } = open({ ...SCAN, eventType: 'podcast.new_episodes', podcast: { show: 'tea', episode: 'pier' } })

    expect(await screen.findByText('Another page')).toBeInTheDocument()
    expect(patch.mock.calls).toEqual([['/api/notifications/scan/read']])
    expect(router.state.location.pathname).toBe('/podcasts/episodes/pier')
    expect(router.state.historyAction).toBe('REPLACE')
  })

  it('shows title, text and time to a member when only the administration has a page for it', async () => {
    const { router } = open(SCAN)

    expect(screen.getByRole('status', { name: 'Opening the notification…' })).toBeInTheDocument()
    expect(await screen.findByRole('heading', { level: 1, name: SCAN.title! })).toBeInTheDocument()
    expect(screen.getByText(SCAN.body!)).toBeInTheDocument()
    expect(screen.getByText(formatDateTime(SCAN.createdAt, 'en'))).toHaveAttribute('datetime', SCAN.createdAt)
    expect(router.state.location.pathname).toBe('/notifications/scan')
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  it('has a link to the administration for an administrator, and stays beside the player', async () => {
    signInWith('ROLE_USER', 'ROLE_ADMIN')
    const { router } = open(SCAN)

    const link = await screen.findByRole('link', { name: 'Open in Admin' })
    expect(router.state.location.pathname).toBe('/notifications/scan')
    await userEvent.click(link)
    expect(router.state.location.pathname).toBe('/admin/library')
  })

  it.each(['user.password_changed', 'token.revoked'])('has no such link for %s, which is about the own account', async eventType => {
    signInWith('ROLE_USER', 'ROLE_ADMIN')
    open({ ...SCAN, category: 'security', eventType })

    await screen.findByRole('heading', { level: 1 })
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  it.each([
    ['it was deleted', 404],
    ['it belongs to another account', 403],
  ])('says that it is gone when %s', async (_, status) => {
    open(refusedWith(status, 'Refused'))

    expect(await screen.findByRole('alert')).toHaveTextContent('This notification is gone.')
    expect(patch).toHaveBeenCalledOnce()
  })

  it('can be tried again after a failure', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    open(refusedWith(503, 'Not now'))
    await vi.advanceTimersByTimeAsync(5_000)
    vi.useRealTimers()
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not open this notification.')

    patch.mockResolvedValue({ data: { data: SCAN } })
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('heading', { name: SCAN.title! })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('counts one unread less when the list knows it', async () => {
    useNotificationStore.setState({ notifications: [{ ...SCAN, isRead: false }], unreadCount: 3 })
    const { client } = open(SCAN)
    await screen.findByRole('heading', { level: 1 })

    expect(useNotificationStore.getState().unreadCount).toBe(2)
    expect(useNotificationStore.getState().notifications).toEqual([SCAN])
    expect(client.getQueryData(unreadCountKey)).toBe(2)
  })
})
