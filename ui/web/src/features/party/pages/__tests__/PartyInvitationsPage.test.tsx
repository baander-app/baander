import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Link } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { audioService } from '@/features/player/services/audio-service'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { NotificationItem } from '@/features/notification/components/NotificationItem'
import type { NotificationItem as NotificationItemData } from '@/features/notification/api/notification-api'
import { usePartyEntryStore } from '../../stores/party-entry-store'
import { usePartyPlaybackStore } from '../../stores/party-playback-store'
import { usePartyStore } from '../../stores/party-store'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '../../services/party-playback-controller'
import { PartyInvitationsPage } from '../PartyInvitationsPage'
import { PartyLinkPage } from '../PartyLinkPage'
import {
  OTHER_PARTY_ID,
  PARTY_ID,
  fakeServer,
  preview,
  registerFakeSocket,
  renderRoutes,
  setWindowWidth,
} from './party-entry-harness'

vi.mock('../../components/PartyStage', () => ({
  PartyStage: ({ publicId }: { publicId: string }) => <section data-testid="party-stage" data-party={publicId} />,
}))
vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-entry-server')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
// The notifications here are read already, so a click marks nothing read.
vi.mock('@/features/notification/hooks/use-notification-actions', () => ({
  useNotificationActions: () => ({ markRead: { isPending: false } }),
}))

const controller = {
  playHere: vi.fn(() => true),
}

let unregisterSocket: () => void
let unregisterController: () => void

const ROUTES = [
  { path: '/party/invitations', element: <PartyInvitationsPage /> },
  { path: '/party/:publicId', element: <PartyLinkPage /> },
]

function location(): string {
  return screen.getByRole('status', { name: 'Location' }).textContent ?? ''
}

function invite(partyId: string, kind: 'jam' | 'watch_party', host: string | null) {
  return {
    partyId,
    kind,
    hostDisplayName: host,
    invitedAt: '2026-12-12T19:58:00+00:00',
  }
}

function row(kind: string): HTMLElement {
  const label = screen.getByText(kind)
  const item = label.closest('li')
  if (item === null) {
    throw new Error(`No invitation row for ${kind}`)
  }
  return item
}

beforeEach(() => {
  fakeServer.reset()
  setWindowWidth(1440)
  vi.spyOn(audioService, 'resumeContextIfNeeded').mockResolvedValue(undefined)
  unregisterSocket = registerFakeSocket()
  unregisterController = registerPartyPlaybackController(controller as unknown as PartyPlaybackController)
})

afterEach(() => {
  cleanup()
  unregisterSocket()
  unregisterController()
  vi.restoreAllMocks()
  controller.playHere.mockClear()
  usePartyStore.getState().reset()
  usePartyEntryStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

describe('the party invitations', () => {
  it('lists each pending invitation with its host and Join, and opens the party joined from it', async () => {
    fakeServer.invitations = [
      invite(PARTY_ID, 'watch_party', 'Anna'),
      invite(OTHER_PARTY_ID, 'jam', null),
    ]
    fakeServer.previews.set(PARTY_ID, preview({ status: 'member', kind: 'watch_party' }))
    renderRoutes(ROUTES, '/party/invitations')

    expect(await screen.findByRole('heading', { name: 'Party invitations' })).toBeInTheDocument()
    await screen.findByText('Watch party')
    expect(within(row('Watch party')).getByText('Hosted by Anna')).toBeInTheDocument()
    expect(within(row('Jam')).getByText('Nobody hosts it right now')).toBeInTheDocument()

    await userEvent.click(within(row('Watch party')).getByRole('button', { name: 'Join' }))

    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    await waitFor(() => expect(location()).toBe(`/party/${PARTY_ID}`))
    expect(await screen.findByTestId('party-stage')).toBeInTheDocument()
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/join`)).toHaveLength(1)
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
    expect(controller.playHere).toHaveBeenCalledOnce()
  })

  it('takes a declined party off the list and keeps the others', async () => {
    fakeServer.invitations = [
      invite(PARTY_ID, 'watch_party', 'Anna'),
      invite(OTHER_PARTY_ID, 'jam', null),
    ]
    renderRoutes(ROUTES, '/party/invitations')
    await screen.findByText('Watch party')
    const answer = fakeServer.hold('DELETE', `/api/party/sessions/invitations/${PARTY_ID}`)

    await userEvent.click(within(row('Watch party')).getByRole('button', { name: 'Decline' }))

    expect(within(row('Watch party')).getByRole('button', { name: 'Declining…' })).toBeDisabled()
    expect(within(row('Watch party')).getByRole('button', { name: 'Join' })).toBeDisabled()

    act(() => answer.release())

    await waitFor(() => expect(screen.queryByText('Watch party')).toBeNull())
    expect(within(row('Jam')).getByRole('button', { name: 'Decline' })).toBeEnabled()
    expect(fakeServer.sent('DELETE', `/api/party/sessions/invitations/${PARTY_ID}`)).toHaveLength(1)
    expect(screen.queryByRole('alert')).toBeNull()
    expect(location()).toBe('/party/invitations')
  })

  it('keeps the invitation and says so when declining it fails', async () => {
    fakeServer.invitations = [invite(PARTY_ID, 'jam', 'Anna')]
    fakeServer.refusals.set(`DELETE /api/party/sessions/invitations/${PARTY_ID}`, 'unknown')
    renderRoutes(ROUTES, '/party/invitations')

    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('That did not work. Check your connection and try again.')
    expect(screen.getByRole('button', { name: 'Decline' })).toBeEnabled()
  })

  it('agrees with the party link on an answer given at either of them', async () => {
    fakeServer.invitations = [
      invite(PARTY_ID, 'watch_party', 'Anna'),
      invite(OTHER_PARTY_ID, 'jam', 'Ben'),
    ]
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited', kind: 'watch_party' }))
    fakeServer.previews.set(OTHER_PARTY_ID, preview({ publicId: OTHER_PARTY_ID, status: 'invited', kind: 'jam' }))
    const pages = (
      <nav>
        <Link to="/party/invitations">All invitations</Link>
        <Link to={`/party/${PARTY_ID}`}>Party of Anna</Link>
        <Link to={`/party/${OTHER_PARTY_ID}`}>Party of Ben</Link>
      </nav>
    )
    renderRoutes(ROUTES.map(({ path, element }) => ({ path, element: <>{pages}{element}</> })), `/party/${OTHER_PARTY_ID}`)
    await screen.findByRole('button', { name: 'Decline' })
    await userEvent.click(screen.getByRole('link', { name: 'All invitations' }))
    await screen.findByText('Watch party')

    await userEvent.click(screen.getByRole('link', { name: 'Party of Anna' }))
    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }))
    await screen.findByText('You declined this invitation. You can still join while the party runs.')
    await userEvent.click(screen.getByRole('link', { name: 'All invitations' }))

    expect(await screen.findByText('Jam')).toBeInTheDocument()
    expect(screen.queryByText('Watch party')).toBeNull()

    await userEvent.click(screen.getByRole('button', { name: 'Decline' }))
    await screen.findByText('You have no party invitations.')
    await userEvent.click(screen.getByRole('link', { name: 'Party of Ben' }))

    expect(await screen.findByText('You declined this invitation. You can still join while the party runs.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Decline' })).toBeNull()
  })

  it('says so when no invitation waits', async () => {
    renderRoutes(ROUTES, '/party/invitations')

    expect(await screen.findByText('You have no party invitations.')).toBeInTheDocument()
  })

  it('says why a stale invitation cannot be joined, and reads the list again', async () => {
    fakeServer.invitations = [invite(PARTY_ID, 'jam', 'Anna')]
    fakeServer.refusals.set(`POST /api/party/sessions/${PARTY_ID}/join`, 'party_ended')
    renderRoutes(ROUTES, '/party/invitations')
    const join = await screen.findByRole('button', { name: 'Join' })
    fakeServer.invitations = []

    await userEvent.click(join)

    expect(await screen.findByRole('alert')).toHaveTextContent('The party has ended. Ask the host to start a new one.')
    expect(await screen.findByText('You have no party invitations.')).toBeInTheDocument()
    expect(location()).toBe('/party/invitations')
    expect(usePartyStore.getState().sessionId).toBeNull()
  })
})

describe('a party notification', () => {
  function notification(overrides: Partial<NotificationItemData> = {}): NotificationItemData {
    return {
      publicId: 'notificationParty0001',
      category: 'party',
      eventType: 'party.invited',
      title: 'Anna invited you to a jam',
      body: 'Join from the party link.',
      parameters: null,
      party: PARTY_ID,
      podcast: null,
      isRead: true,
      createdAt: '2026-12-12T19:58:00+00:00',
      ...overrides,
    }
  }

  function openFrom(item: NotificationItemData) {
    renderRoutes([
      { path: '/music', element: <NotificationItem notification={item} /> },
      ...ROUTES,
    ], '/music')
  }

  it('offers Join and opens the party it invites to, which offers the invitee Join', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited', kind: 'jam' }))
    openFrom(notification())

    const item = screen.getByRole('button', { name: /Anna invited you to a jam/ })
    expect(within(item).getByText('Join')).toBeInTheDocument()

    await userEvent.click(item)

    expect(location()).toBe(`/party/${PARTY_ID}`)
    expect(await screen.findByRole('heading', { name: 'Jam' })).toBeInTheDocument()
    expect(screen.getByText('Hosted by Anna')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Join' })).toBeInTheDocument()
  })

  it('says why a stale invitation cannot be joined', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'ended' }))
    openFrom(notification())

    await userEvent.click(screen.getByRole('button', { name: /Anna invited you to a jam/ }))

    expect(location()).toBe(`/party/${PARTY_ID}`)
    expect(await screen.findByText('This party has ended.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull()
  })

  it('opens the invitations when it names no party', async () => {
    fakeServer.invitations = [invite(PARTY_ID, 'jam', 'Anna')]
    openFrom(notification({ party: null }))

    await userEvent.click(screen.getByRole('button', { name: /Anna invited you to a jam/ }))

    expect(location()).toBe('/party/invitations')
    expect(await screen.findByRole('button', { name: 'Join' })).toBeInTheDocument()
  })
})
