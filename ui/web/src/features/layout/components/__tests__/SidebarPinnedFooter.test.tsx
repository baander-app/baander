import { cleanup, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import { getGetUserSettingsIndexQueryKey, useGetUserSettingsIndex } from '@/shared/api-client/gen/endpoints'
import { SidebarPinnedFooter } from '../SidebarPinnedFooter'
import { MEDIA_TYPES, useMediaModeStore } from '../../stores/media-mode-store'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))
vi.mock('@/features/notification/components/NotificationPopout', () => ({ NotificationPopout: () => null }))

const initialAuth = useAuthStore.getState()
const request = vi.mocked(customInstance)

function signIn(roles: string[]) {
  useAuthStore.setState({
    user: { publicId: 'member', roles } as unknown as typeof initialAuth.user,
  })
}

/** Answers `matchMedia` as a phone does. */
function narrowWindow() {
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: query === '(max-width: 767px)',
    media: query,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
  }))
}

function SettingsReader() {
  useGetUserSettingsIndex({ query: { retry: false } })
  return null
}

function renderFooter({ path = '/music', collapsed = false } = {}) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <SidebarPinnedFooter collapsed={collapsed} />
        <SettingsReader />
      </MemoryRouter>
    </QueryClientProvider>,
  )
  return client
}

const footer = () => screen.getByRole('navigation', { name: 'Settings and notifications' })

/** The names of the footer's entries in their order. */
function entries(): string[] {
  return [...footer().querySelectorAll('a, button')].map((entry) => entry.getAttribute('aria-label') ?? entry.textContent ?? '')
}

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  request.mockReset()
  useAuthStore.setState(initialAuth, true)
  useNotificationStore.getState().resetForPrincipal()
  useMediaModeStore.setState({ activeMedia: 'music' })
})

describe('the sidebar footer', () => {
  it.each(MEDIA_TYPES)('has the same entries in the same order in %s', (media) => {
    useMediaModeStore.setState({ activeMedia: media })
    request.mockResolvedValue({ data: [] })
    signIn(['ROLE_USER'])
    renderFooter()
    expect(entries()).toEqual(['Settings', 'Notifications'])
    cleanup()

    signIn(['ROLE_ADMIN'])
    renderFooter()
    expect(entries()).toEqual(['Settings', 'Admin', 'Notifications'])
    expect(within(footer()).getByRole('link', { name: 'Admin' })).toHaveAttribute('href', '/admin')
  })

  it.each([
    ['are read', () => Promise.resolve({ data: [{ key: 'party.may_host', value: false }] })],
    ['cannot be read', () => Promise.reject(new Error('Offline'))],
  ])('does not change when the user settings %s', async (_, settle) => {
    let answer!: () => void
    request.mockReturnValue(new Promise((resolve) => { answer = () => resolve(settle()) }))
    signIn(['ROLE_USER'])
    const client = renderFooter()
    expect(entries()).toEqual(['Settings', 'Notifications'])

    answer()

    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).not.toBe('pending'))
    expect(entries()).toEqual(['Settings', 'Notifications'])
  })

  it('marks the current page', () => {
    request.mockResolvedValue({ data: [] })
    signIn(['ROLE_ADMIN'])
    renderFooter({ path: '/settings' })

    expect(within(footer()).getByRole('link', { name: 'Settings' })).toHaveAttribute('aria-current', 'page')
    expect(within(footer()).getByRole('link', { name: 'Admin' })).not.toHaveAttribute('aria-current')
    cleanup()

    renderFooter({ path: '/music' })
    expect(footer().querySelector('[aria-current]')).toBeNull()
  })

  it('shows words on a wide window and icons with tooltips on a phone with the navigation closed', async () => {
    const user = userEvent.setup()
    request.mockResolvedValue({ data: [] })
    signIn(['ROLE_ADMIN'])
    useNotificationStore.getState().setUnreadCount(12)
    renderFooter({ collapsed: true })
    expect(within(footer()).getByText('Settings')).toBeInTheDocument()
    expect(within(footer()).getByText('12')).toBeInTheDocument()
    cleanup()

    narrowWindow()
    renderFooter({ collapsed: false })
    expect(within(footer()).getByText('Settings')).toBeInTheDocument()
    cleanup()

    renderFooter({ collapsed: true })
    expect(entries()).toEqual(['Settings', 'Admin', '12 unread notifications'])
    expect(within(footer()).queryByText('Settings')).toBeNull()
    expect(within(footer()).queryByText('12')).toBeNull()
    expect(within(footer()).getByTestId('unread-dot')).toBeInTheDocument()

    await user.tab()
    expect(within(footer()).getByRole('link', { name: 'Settings' })).toHaveFocus()
    expect(await screen.findByRole('tooltip', { name: 'Settings' })).toBeInTheDocument()
  })
})
