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

const SETTINGS_URL = `/api/admin/users/${ALICE.publicId}/settings`
const HOSTING_URL = `${SETTINGS_URL}/party.may_host`
const SUBSCRIBE_URL = `${SETTINGS_URL}/podcast.subscribe`
const DOWNLOAD_ALLOWED_URL = `${SETTINGS_URL}/download.allowed`
const DOWNLOAD_QUALITY_URL = `${SETTINGS_URL}/download.max_quality`
const DOWNLOAD_ACTIVE_URL = `${SETTINGS_URL}/download.max_active`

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

function maySubscribe(value: boolean): AdminUserSetting {
  return { ...mayHost(value), key: 'podcast.subscribe', label: 'May subscribe to podcasts' }
}

function downloadAllowed(value: boolean): AdminUserSetting {
  return {
    key: 'download.allowed',
    label: 'May download',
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

function maxQuality(value: string): AdminUserSetting {
  return {
    key: 'download.max_quality',
    label: 'Highest download resolution',
    type: 'enum',
    options: [
      { value: 'unlimited', label: 'No limit' },
      { value: '720p', label: '720p' },
      { value: '1080p', label: '1080p' },
    ],
    userEditable: false,
    storedValue: value === 'unlimited' ? null : value,
    storedValueValid: true,
    value,
    resetValue: 'unlimited',
    source: value === 'unlimited' ? 'default' : 'user',
  }
}

function maxActive(value: number): AdminUserSetting {
  return {
    key: 'download.max_active',
    label: 'Downloads at once',
    type: 'integer',
    options: [],
    userEditable: false,
    storedValue: value === 0 ? null : value,
    storedValueValid: true,
    value,
    resetValue: 0,
    source: value === 0 ? 'default' : 'user',
  }
}

/** Whether the fake server lets Alice host, subscribe to podcasts and download, and her download caps. */
let hosting: boolean
let subscribing: boolean
let downloadPermission: boolean
let quality: string
let active: number

function serve() {
  mockRequest.mockImplementation(async (url: string, options: { method?: string; body?: unknown }) => {
    const method = options.method ?? 'GET'
    if (method === 'GET' && url === SETTINGS_URL) {
      return {
        data: [mayHost(hosting), maySubscribe(subscribing), downloadAllowed(downloadPermission), maxQuality(quality), maxActive(active)],
      }
    }
    if (method === 'PUT' && url === HOSTING_URL) {
      hosting = JSON.parse(String(options.body)).value

      return { data: mayHost(hosting) }
    }
    if (method === 'PUT' && url === SUBSCRIBE_URL) {
      subscribing = JSON.parse(String(options.body)).value

      return { data: maySubscribe(subscribing) }
    }
    if (method === 'PUT' && url === DOWNLOAD_ALLOWED_URL) {
      downloadPermission = JSON.parse(String(options.body)).value

      return { data: downloadAllowed(downloadPermission) }
    }
    if (method === 'PUT' && url === DOWNLOAD_QUALITY_URL) {
      quality = JSON.parse(String(options.body)).value

      return { data: maxQuality(quality) }
    }
    if (method === 'PUT' && url === DOWNLOAD_ACTIVE_URL) {
      active = JSON.parse(String(options.body)).value

      return { data: maxActive(active) }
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
    subscribing = true
    downloadPermission = true
    quality = 'unlimited'
    active = 0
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
      'Edit', 'Assign Roles', 'Library access', 'Reset Password',
      'Highest download resolution', 'Downloads at once', 'Disable', 'Delete',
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

  it('takes the right to subscribe to podcasts from a user', async () => {
    const user = userEvent.setup()
    renderActions(ALICE, true)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    const toggle = await screen.findByRole('menuitemcheckbox', { name: 'May subscribe to podcasts' })
    await waitFor(() => expect(toggle).toHaveAttribute('aria-checked', 'true'))
    await user.click(toggle)

    await waitFor(() => expect(screen.getByRole('menuitemcheckbox', { name: 'May subscribe to podcasts' }))
      .toHaveAttribute('aria-checked', 'false'))
    expect(settingRequests().filter((request) => request.method === 'PUT')).toEqual([
      { method: 'PUT', url: SUBSCRIBE_URL, body: { value: false } },
    ])
  })

  it('states that files on devices stay on the download toggle and writes the permission when toggled', async () => {
    const user = userEvent.setup()
    renderActions(ALICE, true)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    const toggle = await screen.findByRole('menuitemcheckbox', { name: 'May download; files on devices stay' })
    await waitFor(() => expect(toggle).toHaveAttribute('aria-checked', 'true'))
    await user.click(toggle)

    await waitFor(() => expect(screen.getByRole('menuitemcheckbox', { name: 'May download; files on devices stay' }))
      .toHaveAttribute('aria-checked', 'false'))
    expect(settingRequests().filter((request) => request.method === 'PUT')).toEqual([
      { method: 'PUT', url: DOWNLOAD_ALLOWED_URL, body: { value: false } },
    ])
  })

  it('caps the highest download resolution and number of active downloads from the user menu', async () => {
    const user = userEvent.setup()
    renderActions(ALICE, true)

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    await waitFor(() => expect(screen.getByRole('menuitemcheckbox', { name: /May download/ }))
      .not.toHaveAttribute('aria-busy', 'true'))
    screen.getByRole('menuitem', { name: 'Highest download resolution' }).focus()
    await user.keyboard('{ArrowRight}')
    await user.click(await screen.findByRole('menuitemradio', { name: '720p' }))
    await waitFor(() => expect(settingRequests().filter((request) => request.method === 'PUT')).toEqual([
      { method: 'PUT', url: DOWNLOAD_QUALITY_URL, body: { value: '720p' } },
    ]))

    await user.click(screen.getByRole('button', { name: 'Actions for alice@baander.app' }))
    screen.getByRole('menuitem', { name: 'Downloads at once' }).focus()
    await user.keyboard('{ArrowRight}')
    await user.click(await screen.findByRole('menuitemradio', { name: '2' }))
    await waitFor(() => expect(settingRequests().filter((request) => request.method === 'PUT')).toEqual([
      { method: 'PUT', url: DOWNLOAD_QUALITY_URL, body: { value: '720p' } },
      { method: 'PUT', url: DOWNLOAD_ACTIVE_URL, body: { value: 2 } },
    ]))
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
