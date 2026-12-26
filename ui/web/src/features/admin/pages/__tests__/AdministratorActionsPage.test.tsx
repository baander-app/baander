import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { AdministratorActionResource } from '@/shared/api-client/gen/endpoints'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveRecoveryEvent, LiveSnapshot } from '@/shared/live/recovery'
import { render } from '../../../../../tests/test-utils'
import { adminLiveDescriptors } from '../../live-descriptors'
import { AdminSecurityPage } from '../AdminSecurityPage'
import { AdministratorActionsPage } from '../AdministratorActionsPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))
vi.mock('../AdminUsersPage', () => ({ AdminUsersPage: () => <p>The users</p> }))

const auth = vi.hoisted(() => ({ roles: [] as string[] }))
vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: (selector: (state: { user: { roles: string[] } }) => unknown) =>
    selector({ user: { roles: auth.roles } }),
}))

const request = vi.mocked(customInstance)

const ADA = { publicId: 'AdaPublicIdentity0001', name: 'Ada' }
const METTE = { publicId: 'MettePublicIdentity01', name: 'Mette' }

function action(overrides: Partial<AdministratorActionResource>): AdministratorActionResource {
  return {
    action: 'party_ended',
    occurredAt: '2026-12-26T16:30:00+00:00',
    byConsole: false,
    actor: ADA,
    affectedUser: METTE,
    subjectId: null,
    details: {},
    ...overrides,
  }
}

let rows: AdministratorActionResource[]

beforeEach(() => {
  auth.roles = ['ROLE_SUPER_ADMIN']
  rows = []
  request.mockImplementation(async (address: string) => {
    const [url, query] = address.split('?')
    if (url !== '/api/admin/actions') {
      throw new Error(`Unexpected ${address}`)
    }
    const parameters = new URLSearchParams(query)
    const limit = Number(parameters.get('limit'))
    const offset = Number(parameters.get('offset'))

    return {
      data: rows.slice(offset, offset + limit),
      meta: { total: rows.length, limit, offset },
    }
  })
})

const resources: Array<() => void> = []

afterEach(() => {
  cleanup()
  resources.splice(0).reverse().forEach((release) => release())
  vi.clearAllMocks()
})

/** The app's client, whose coordinator decides when a mounted list is read again. */
function liveClient(): QueryClient {
  const client = new OwnedQueryClient()
  const snapshot: LiveSnapshot = {
    status: 'current',
    authorityReady: true,
    families: ['admin-security'],
    authorizationFingerprint: 'a'.repeat(16),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  let emit: (event: LiveRecoveryEvent) => void = () => undefined
  const coordinator = new LiveQueryCoordinator(client, {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: (listener: typeof emit) => {
      emit = listener

      return () => undefined
    },
    completeRecovery: vi.fn(),
    resourceReadFailed: vi.fn(),
  }, adminLiveDescriptors)
  client.setCoordinator(coordinator)
  resources.push(() => client.dispose(), client.attach(), coordinator.start())
  emit({
    type: 'baseline',
    authority: {
      version: 1,
      families: [...snapshot.families],
      authorizationFingerprint: snapshot.authorizationFingerprint!,
      health: snapshot.health,
    },
  })

  return client
}

function renderPage(
  page = <AdministratorActionsPage />,
  address = '/admin/security',
  client = new QueryClient({ defaultOptions: { queries: { retry: false } } }),
) {
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[address]}>{page}</MemoryRouter>
    </QueryClientProvider>,
  )
}

async function sentences(): Promise<(string | null)[]> {
  const list = await screen.findByRole('list', { name: 'Administrator actions' })

  return within(list).getAllByRole('listitem').map((row) => row.querySelector('p')?.textContent ?? null)
}

describe('the administrator actions', () => {
  it('says who did what to whom', async () => {
    rows = [
      action({}),
      action({ affectedUser: null }),
      action({ action: 'party_member_removed', details: { member: true } }),
      action({ action: 'party_member_removed', details: { member: false } }),
      action({ action: 'party_room_deleted' }),
      action({ action: 'user_setting_changed', details: { key: 'party.may_host', oldValue: null, newValue: false } }),
      action({ action: 'user_setting_changed', details: { key: 'language', oldValue: 'da', newValue: null } }),
      action({ action: 'person_changed', byConsole: true, actor: null, affectedUser: null, details: { operation: 'merge' } }),
    ]
    renderPage()

    expect(await sentences()).toEqual([
      'Ada ended a party that Mette hosted.',
      'Ada ended a party.',
      'Ada removed Mette from a party.',
      'Ada removed Mette, who was not in it, from a party.',
      'Ada deleted a party room of Mette.',
      'Ada changed party.may_host of Mette from the default to off.',
      'Ada changed language of Mette from da to the default.',
      'The console changed a person of the catalog (merge).',
    ])
  })

  it('names the cleared rate limiter, counts several and lists those that failed', async () => {
    const cleared = { action: 'rate_limiters_cleared', affectedUser: null } as const
    rows = [
      action({ ...cleared, details: { limiters: ['login'], failed: [] } }),
      action({ ...cleared, details: { limiters: ['login', 'lrclib'], failed: ['config_check', 'webauthn'] } }),
    ]
    renderPage()

    expect(await sentences()).toEqual([
      'Ada cleared the rate limiter login.',
      'Ada cleared 2 rate limiters. Not cleared: config_check, webauthn.',
    ])
  })

  it('tells a deleted administrator from the console, and keeps a deleted user nameless', async () => {
    rows = [
      action({ action: 'party_room_deleted', actor: null, affectedUser: null }),
      action({ action: 'party_room_deleted', actor: null, affectedUser: null, byConsole: true }),
    ]
    renderPage()

    expect(await sentences()).toEqual([
      'A deleted administrator deleted a party room of a deleted user.',
      'The console deleted a party room of a deleted user.',
    ])
  })

  it('shows when it happened and the ID of the party', async () => {
    rows = [action({ subjectId: 'PartyPublicIdentity01' })]
    renderPage()

    const row = await screen.findByRole('listitem')
    expect(row.querySelector('time')).toHaveAttribute('datetime', '2026-12-26T16:30:00+00:00')
    expect(within(row).getByText('PartyPublicIdentity01')).toBeInTheDocument()
  })

  it('leads to older actions and back', async () => {
    rows = Array.from({ length: 26 }, (_, index) => action({
      action: 'rate_limiters_cleared',
      details: { limiters: [`limiter-${index}`], failed: [] },
    }))
    renderPage()

    expect(await sentences()).toHaveLength(25)
    expect(screen.getByText('1–25 of 26')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Newer' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'Older' }))
    await waitFor(async () => expect(await sentences()).toEqual(['Ada cleared the rate limiter limiter-25.']))
    expect(screen.getByText('26–26 of 26')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Older' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'Newer' }))
    expect(await screen.findByText('1–25 of 26')).toBeInTheDocument()
  })

  it('goes back to the last page when the one it asks for is gone', async () => {
    rows = Array.from({ length: 26 }, () => action({}))
    renderPage()
    expect(await sentences()).toHaveLength(25)

    rows = rows.slice(0, 25)
    await userEvent.click(screen.getByRole('button', { name: 'Older' }))

    await waitFor(async () => expect(await sentences()).toHaveLength(25))
    expect(screen.queryByRole('button', { name: 'Older' })).not.toBeInTheDocument()
  })

  it('says that nothing happened, and offers another try after a failure', async () => {
    request.mockRejectedValueOnce(new Error('The server is away.'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('The administrator actions could not be loaded.')
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByText('No administrator has done any of this in the past year.')).toBeInTheDocument()
  })
})

describe('the tab of the security page', () => {
  it('opens for a super admin and reads the list again each time', async () => {
    renderPage(<AdminSecurityPage />, '/admin/security', liveClient())
    expect(screen.getByText('The users')).toBeInTheDocument()
    expect(request).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole('tab', { name: 'Administrator actions' }))
    expect(await screen.findByText('No administrator has done any of this in the past year.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: 'Users' }))
    rows = [action({})]
    await userEvent.click(screen.getByRole('tab', { name: 'Administrator actions' }))
    await waitFor(async () => expect(await sentences()).toEqual(['Ada ended a party that Mette hosted.']))
  })

  it('is absent for an administrator, also at its address', () => {
    auth.roles = ['ROLE_ADMIN']
    renderPage(<AdminSecurityPage />, '/admin/security?tab=actions')

    expect(screen.queryByRole('tab', { name: 'Administrator actions' })).not.toBeInTheDocument()
    expect(screen.getByText('The users')).toBeInTheDocument()
    expect(request).not.toHaveBeenCalled()
  })
})
