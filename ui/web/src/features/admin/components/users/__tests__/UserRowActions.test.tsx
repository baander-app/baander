import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../../tests/test-utils'
import { UserRowActions } from '../UserRowActions'
import { type AdminUser, type AdminUserSetting } from '../../../api/user-admin-api'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))

const mockRequest = vi.mocked(customInstance)

const ALICE: AdminUser = {
  publicId: 'AlicePublicIdentity01',
  email: 'alice@baander.app',
  name: 'Alice',
  roles: ['ROLE_USER'],
  disabled: false,
  guest: false,
  guestExpiresAt: null,
  createdAt: '2026-10-07T12:00:00+00:00',
}

const CLEO: AdminUser = {
  publicId: 'CleoPublicIdentity001',
  email: null,
  name: 'Cleo',
  roles: ['ROLE_USER'],
  disabled: false,
  guest: true,
  guestExpiresAt: '2026-12-20T18:00:00+00:00',
  createdAt: '2026-12-13T18:00:00+00:00',
}

const HOSTING_URL = `/api/admin/users/${ALICE.publicId}/settings/party.may_host`

function mayHost(value: boolean): AdminUserSetting {
  return {
    key: 'party.may_host',
    label: 'May host parties',
    type: 'boolean',
    options: [],
    userEditable: false,
    storedValue: value ? null : false,
    storedValueValid: true,
    value,
    resetValue: true,
    source: value ? 'default' : 'user',
  }
}

/** Whether the fake server lets Alice host. */
let hosting: boolean

function serve() {
  mockRequest.mockImplementation(async (url: string, options: { method?: string; body?: unknown }) => {
    const method = options.method ?? 'GET'
    if (method === 'GET' && url === `/api/admin/users/${ALICE.publicId}/settings`) {
      return { data: [mayHost(hosting)] }
    }
    if (method === 'PUT' && url === HOSTING_URL) {
      hosting = JSON.parse(String(options.body)).value

      return { data: mayHost(hosting) }
    }

    throw new Error(`Unexpected ${method} ${url}`)
  })
}

function settingRequests() {
  return mockRequest.mock.calls
    .filter(([url]) => url.includes('/settings'))
    .map(([url, options]) => ({
      method: (options as { method?: string }).method ?? 'GET',
      url,
      body: (options as { body?: unknown }).body === undefined
        ? undefined
        : JSON.parse(String((options as { body?: unknown }).body)),
    }))
}

function renderActions(user: AdminUser, canManage: boolean) {
  const handlers = {
    onEdit: vi.fn(),
    onAssignRoles: vi.fn(),
    onLibraryAccess: vi.fn(),
    onResetPassword: vi.fn(),
    onToggle: vi.fn(),
    onDelete: vi.fn(),
    onExtendGuest: vi.fn(),
    onNewSetupLink: vi.fn(),
  }
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <UserRowActions user={user} canManage={canManage} {...handlers} />
    </QueryClientProvider>,
  )

  return handlers
}

describe('UserRowActions', () => {
  beforeAll(() => {
    // Radix menus use pointer capture and scrolling, which jsdom lacks.
    Element.prototype.hasPointerCapture = () => false
    Element.prototype.releasePointerCapture = () => {}
    Element.prototype.scrollIntoView = () => {}
  })

  beforeEach(() => {
    hosting = true
    mockRequest.mockReset()
    serve()
  })

  afterEach(() => {
    cleanup()
  })

  it('offers a super admin every user action', async () => {
    const user = userEvent.setup()
    renderActions(ALICE, true)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))

    expect(screen.getAllByRole('menuitem').map((item) => item.textContent?.trim())).toEqual([
      'Edit', 'Assign Roles', 'Library access', 'Reset Password', 'Disable', 'Delete',
    ])
  })

  it('opens library access for a super admin', async () => {
    const user = userEvent.setup()
    const handlers = renderActions(ALICE, true)

    const trigger = screen.getByRole('button', { name: 'Actions for alice@baander.app' })
    await user.click(trigger)
    await user.click(screen.getByRole('menuitem', { name: 'Library access' }))

    expect(handlers.onLibraryAccess).toHaveBeenCalledExactlyOnceWith(trigger)
  })

  it('offers an admin who is not a super admin only a view of the user', async () => {
    const user = userEvent.setup()
    const handlers = renderActions(ALICE, false)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    expect(screen.getAllByRole('menuitem').map((item) => item.textContent?.trim())).toEqual(['View'])
    expect(screen.queryByRole('menuitemcheckbox')).not.toBeInTheDocument()

    await user.click(screen.getByRole('menuitem', { name: 'View' }))
    expect(handlers.onEdit).toHaveBeenCalledOnce()
    expect(settingRequests()).toEqual([])
  })

  it('shows whether the user may host parties and writes the hosting permission when toggled', async () => {
    const user = userEvent.setup()
    renderActions(ALICE, true)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    const toggle = await screen.findByRole('menuitemcheckbox', { name: 'May host parties' })
    await waitFor(() => expect(toggle).toHaveAttribute('aria-checked', 'true'))
    await user.click(toggle)

    await waitFor(() => expect(screen.getByRole('menuitemcheckbox', { name: 'May host parties' }))
      .toHaveAttribute('aria-checked', 'false'))
    expect(settingRequests().filter((request) => request.method === 'PUT')).toEqual([
      { method: 'PUT', url: HOSTING_URL, body: { value: false } },
    ])
  })

  it('offers a guest an extension and a new setup link, and no hosting toggle', async () => {
    const user = userEvent.setup()
    const handlers = renderActions(CLEO, true)

    await user.click(screen.getByRole('button', { name: 'Actions for Cleo' }))

    expect(screen.getAllByRole('menuitem').map((item) => item.textContent?.trim())).toEqual([
      'Edit', 'Assign Roles', 'Library access', 'Reset Password', 'Extend', 'New setup link', 'Disable', 'Delete',
    ])
    expect(screen.queryByRole('menuitemcheckbox')).not.toBeInTheDocument()
    expect(settingRequests()).toEqual([])

    screen.getByRole('menuitem', { name: 'Extend' }).focus()
    await user.keyboard('{ArrowRight}')
    expect((await screen.findAllByRole('menuitem', { name: /^By a |^Remove the expiry$/ })).map((item) => item.textContent))
      .toEqual(['By a day', 'By a week', 'By a month', 'Remove the expiry'])
    await user.keyboard('{ArrowDown}{Enter}')
    expect(handlers.onExtendGuest).toHaveBeenCalledExactlyOnceWith('week')

    await user.click(screen.getByRole('button', { name: 'Actions for Cleo' }))
    await user.click(screen.getByRole('menuitem', { name: 'New setup link' }))
    expect(handlers.onNewSetupLink).toHaveBeenCalledOnce()
  })
})
