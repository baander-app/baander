import { cleanup, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { protectedRoutes } from '@/features/layout/routes'
import { render } from '../../../../../../tests/test-utils'

vi.mock('@/features/admin/pages/AdminOverviewPage', () => ({
  AdminOverviewPage: () => <p>Admin overview</p>,
}))
vi.mock('@/features/admin/pages/AdminPartiesPage', () => ({
  AdminPartiesPage: () => <p>Running parties</p>,
}))
vi.mock('@/features/admin/components/layout/AdminNotificationBell', () => ({
  AdminNotificationBell: () => null,
}))

const initialAuth = useAuthStore.getState()

function signIn(roles: string[]) {
  useAuthStore.setState({
    isAuthenticated: true,
    user: {
      publicId: 'AdminPublicIdentity01',
      email: 'admin@baander.app',
      name: 'Admin',
      roles,
      emailVerifiedAt: '2026-10-01T00:00:00Z',
    },
  })
}

/** The application's own protected routes, opened at the address the administrator typed. */
function open(address: string) {
  const router = createMemoryRouter(protectedRoutes, { initialEntries: [address] })
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  )

  return router
}

describe('the super-admin parties route', () => {
  // The routes load it on demand, which takes longer than a query waits while other tests run.
  beforeAll(() => import('@/features/admin/admin-area'), 30_000)

  afterEach(() => {
    cleanup()
    useAuthStore.setState(initialAuth, true)
  })

  it('sends an ordinary admin who types the parties address to the admin overview, without a Parties entry', async () => {
    signIn(['ROLE_USER', 'ROLE_ADMIN'])

    const router = open('/admin/parties')

    expect(await screen.findByText('Admin overview')).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/admin')
    expect(screen.queryByText('Running parties')).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Overview' })).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Parties' })).not.toBeInTheDocument()
  })

  it('opens the parties page for a super admin from the sidebar', async () => {
    signIn(['ROLE_USER', 'ROLE_SUPER_ADMIN'])
    const user = userEvent.setup()

    const router = open('/admin')
    await user.click(await screen.findByRole('link', { name: 'Parties' }))

    expect(await screen.findByText('Running parties')).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/admin/parties')
  })
})
