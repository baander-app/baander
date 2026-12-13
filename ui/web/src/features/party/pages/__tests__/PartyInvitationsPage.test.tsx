import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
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
