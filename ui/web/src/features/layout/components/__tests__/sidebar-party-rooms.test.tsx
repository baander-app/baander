import { forwardRef } from 'react'
import { cleanup, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import { getGetUserSettingsIndexQueryKey } from '@/shared/api-client/gen/endpoints'
import { SidebarPinnedFooter } from '../SidebarPinnedFooter'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))
vi.mock('@/features/notification/components/NotificationBell', () => ({
  NotificationBell: forwardRef<HTMLButtonElement>((props, ref) => <button ref={ref} type="button" {...props}>Notifications</button>),
}))
vi.mock('@/features/notification/components/NotificationPopout', () => ({ NotificationPopout: () => null }))

const request = vi.mocked(customInstance)

function renderFooter(mayHost: boolean) {
  request.mockImplementation(async (url: string) => {
    if (url === '/api/user/settings') {
      return { data: [{ key: 'party.may_host', choice: null, value: mayHost, resetValue: true, source: 'default', editable: false, definition: {} }] }
    }
    throw new Error(`Unexpected ${url}`)
  })
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={client}><MemoryRouter><SidebarPinnedFooter /></MemoryRouter></QueryClientProvider>)
  return client
}

afterEach(() => {
  cleanup()
  request.mockReset()
})

describe('the sidebar footer', () => {
  it('links a user who may host parties to their party rooms', async () => {
    renderFooter(true)

    expect(await screen.findByRole('link', { name: 'Party rooms' })).toHaveAttribute('href', '/party/rooms')
  })

  it('offers no party rooms to a user who may not host', async () => {
    const client = renderFooter(false)

    await waitFor(() => expect(client.getQueryState(getGetUserSettingsIndexQueryKey())?.status).toBe('success'))
    expect(screen.getByRole('link', { name: 'Settings' })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Party rooms' })).toBeNull()
  })
})
