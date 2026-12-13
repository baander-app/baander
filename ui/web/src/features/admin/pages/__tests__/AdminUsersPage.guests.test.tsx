import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders } from 'axios'
import { toast } from 'sonner'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE, customInstance } from '@/shared/api-client/axios-instance'
import type { AdminUser } from '../../api/user-admin-api'
import { render } from '../../../../../tests/test-utils'
import { AdminUsersPage } from '../AdminUsersPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn() },
  customInstance: vi.fn(),
}))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({
  useAdminCheck: () => ({ isAdmin: true, isSuperAdmin: superAdmin, roles: [] }),
}))
vi.mock('sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))

const mockGet = vi.mocked(AXIOS_INSTANCE.get)
const mockRequest = vi.mocked(customInstance)
let superAdmin: boolean

const ALICE: AdminUser = {
  publicId: 'AlicePublicIdentity01',
  email: 'alice@baander.app',
  name: 'Alice',
  roles: ['ROLE_USER'],
  disabled: false,
  guest: false,
  guestExpiresAt: null,
  createdAt: '2026-10-01T00:00:00Z',
}

const CLEO: AdminUser = {
  publicId: 'CleoPublicIdentity001',
  email: null,
  name: 'Cleo',
  roles: ['ROLE_USER'],
  disabled: false,
  guest: true,
  guestExpiresAt: '2026-12-20T12:00:00+00:00',
  createdAt: '2026-12-13T12:00:00+00:00',
}

const DEE: AdminUser = {
  ...CLEO,
  publicId: 'DeePublicIdentity0001',
  name: 'Dee',
  guestExpiresAt: null,
}

const EXTEND_URL = `/api/admin/users/${CLEO.publicId}/extend`

let extendFailure: AxiosError | null

function conflict(message: string) {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 409', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 409, message } },
    status: 409,
    statusText: 'Conflict',
    headers: {},
    config,
  })
}

function serve() {
  mockGet.mockImplementation(async (url: string) => {
    if (url === '/api/admin/users') {
      return { data: { data: [ALICE, CLEO, DEE], meta: { total: 3, limit: 50, offset: 0 } } }
    }
    throw new Error(`Unexpected GET ${url}`)
  })
  mockRequest.mockImplementation(async (url: string, options: { method?: string }) => {
    const method = options.method ?? 'GET'
    if (method === 'GET' && url === '/api/admin/settings') {
      return { data: [{ key: 'admin.can_create_users', value: true, storedValue: null, isExplicit: false, storedValueValid: true }] }
    }
    if (method === 'POST' && url === EXTEND_URL) {
      if (extendFailure) throw extendFailure

      return { data: { ...CLEO, guestExpiresAt: '2026-12-27T12:00:00+00:00', updatedAt: CLEO.createdAt } }
    }
    throw new Error(`Unexpected ${method} ${url}`)
  })
}

function listReads() {
  return mockGet.mock.calls.filter(([url]) => url === '/api/admin/users').length
}

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <AdminUsersPage />
    </QueryClientProvider>,
  )
}

async function row(name: string) {
  return (await screen.findByText(name)).closest('div') as HTMLElement
}

async function extendCleoByAWeek(user: ReturnType<typeof userEvent.setup>) {
  await user.click(await screen.findByRole('button', { name: 'Actions for Cleo' }))
  screen.getByRole('menuitem', { name: 'Extend' }).focus()
  await user.keyboard('{ArrowRight}')
  await screen.findByRole('menuitem', { name: 'By a week' })
  await user.keyboard('{ArrowDown}{Enter}')
}

describe('guest accounts in user management', () => {
  beforeAll(() => {
    Element.prototype.hasPointerCapture = () => false
    Element.prototype.setPointerCapture = () => {}
    Element.prototype.releasePointerCapture = () => {}
    Element.prototype.scrollIntoView = () => {}
  })

  beforeEach(() => {
    superAdmin = true
    extendFailure = null
    mockGet.mockReset()
    mockRequest.mockReset()
    vi.mocked(toast.error).mockReset()
    serve()
  })

  afterEach(() => {
    cleanup()
  })

  it('marks guest accounts as guests with their expiry, and shows that they have no email', async () => {
    mount()

    const cleo = await row('Cleo')
    expect(within(cleo).getByText(/^Guest until Dec 20, 2026, /)).toBeInTheDocument()
    expect(within(cleo).getByText('No email')).toBeInTheDocument()
    expect(within(await row('Dee')).getByText('Guest, no expiry')).toBeInTheDocument()
    expect(within(await row('Alice')).queryByText(/^Guest/)).not.toBeInTheDocument()
  })

  it('extends a guest from its row and refreshes the list', async () => {
    const user = userEvent.setup()
    mount()
    await row('Cleo')
    const readsBefore = listReads()

    await extendCleoByAWeek(user)

    await waitFor(() => expect(mockRequest).toHaveBeenCalledWith(EXTEND_URL, expect.objectContaining({
      method: 'POST',
      body: JSON.stringify({ expiry: 'week' }),
    })))
    await waitFor(() => expect(listReads()).toBeGreaterThan(readsBefore))
    expect(toast.error).not.toHaveBeenCalled()
  })

  it('reports an extension the server refuses', async () => {
    const user = userEvent.setup()
    extendFailure = conflict('The account is not a guest account.')
    mount()

    await extendCleoByAWeek(user)

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(
      'The guest account was not extended: The account is not a guest account.',
    ))
  })

  it('opens a new setup link for the guest whose row it came from', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(await screen.findByRole('button', { name: 'Actions for Cleo' }))
    await user.click(screen.getByRole('menuitem', { name: 'New setup link' }))

    const dialog = await screen.findByRole('dialog', { name: 'New setup link' })
    expect(within(dialog).getByText('Cleo')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Issue new link' })).toBeInTheDocument()
  })

  it('offers guest creation to super admins only', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(await screen.findByRole('button', { name: 'Create guest' }))
    expect(await screen.findByRole('dialog', { name: 'Create guest account' })).toBeInTheDocument()
    cleanup()

    superAdmin = false
    mount()
    expect(await screen.findByRole('button', { name: /Create User/ })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Create guest' })).not.toBeInTheDocument()
  })
})
