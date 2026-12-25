import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import i18n from 'i18next'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { audioService } from '@/features/player/services/audio-service'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { usePartyEntryStore } from '../../stores/party-entry-store'
import { usePartyPlaybackStore } from '../../stores/party-playback-store'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '../../services/party-playback-controller'
import { PARTY_REFUSAL_CODES } from '../../refusal-messages'
import { PartyLinkPage } from '../PartyLinkPage'
import {
  OTHER_PARTY_ID,
  PARTY_ID,
  fakeServer,
  preview,
  registerFakeSocket,
  renderRoutes,
  requestLapse,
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

const controller = {
  playHere: vi.fn(() => true),
}

let unregisterSocket: () => void
let unregisterController: () => void

function openLink(partyId = PARTY_ID) {
  return renderRoutes([
    { path: '/party/:publicId', element: <PartyLinkPage /> },
    { path: '/music', element: <p>Library home</p> },
  ], `/party/${partyId}`)
}

function location(): string {
  return screen.getByRole('status', { name: 'Location' }).textContent ?? ''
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
  usePartyViewStore.getState().reset()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

describe('the party link', () => {
  it('shows an invitee the host, the kind and Join, and joins from the tap', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited', kind: 'jam' }))
    openLink()

    expect(await screen.findByRole('heading', { name: 'Jam' })).toBeInTheDocument()
    expect(screen.getByText('Hosted by Anna')).toBeInTheDocument()
    const answer = fakeServer.hold('POST', `/api/party/sessions/${PARTY_ID}/join`)

    await userEvent.click(screen.getByRole('button', { name: 'Join' }))

    // The browser starts audio only from the tap, so the output resumes before the server answers.
    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    expect(controller.playHere).not.toHaveBeenCalled()
    expect(screen.getByRole('button', { name: 'Joining…' })).toBeDisabled()

    act(() => answer.release())

    await waitFor(() => expect(location()).toBe('/music'))
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
    expect(controller.playHere).toHaveBeenCalledOnce()
    expect(useContextPanelStore.getState().showsParty).toBe(true)
  })

  it('lets an invitee decline, and still offers them Join', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited' }))
    openLink()

    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }))

    expect(await screen.findByText('You declined this invitation. You can still join while the party runs.')).toBeInTheDocument()
    expect(fakeServer.sent('DELETE', `/api/party/sessions/invitations/${PARTY_ID}`)).toHaveLength(1)
    expect(screen.queryByRole('button', { name: 'Decline' })).toBeNull()

    await userEvent.click(screen.getByRole('button', { name: 'Join' }))

    await waitFor(() => expect(usePartyStore.getState().sessionId).toBe(PARTY_ID))
  })

  it('offers nothing to decline to someone the room remembers without an invitation', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited', invitation: null }))
    openLink()

    expect(await screen.findByRole('button', { name: 'Join' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Decline' })).toBeNull()
  })

  it('gives a member of a watch party the stage, with the party open beside it', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'member', kind: 'watch_party' }))
    openLink()

    expect(await screen.findByTestId('party-stage')).toBeInTheDocument()
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
    expect(useContextPanelStore.getState().showsParty).toBe(true)
  })

  it('lets anyone else ask to join, wait for the host, and withdraw the request', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'can_ask' }))
    openLink()

    await userEvent.click(await screen.findByRole('button', { name: 'Ask to join' }))

    const waiting = await screen.findByText('Waiting for Anna…')
    expect(waiting.closest('[role="status"]')).not.toBeNull()
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/requests/`)).toHaveLength(1)

    await userEvent.click(screen.getByRole('button', { name: 'Cancel request' }))

    expect(await screen.findByRole('button', { name: 'Ask to join' })).toBeInTheDocument()
    expect(fakeServer.sent('DELETE', `/api/party/sessions/${PARTY_ID}/requests/me`)).toHaveLength(1)
  })

  it('shows the join control once the host admits a waiting request, and starts the party from the tap', async () => {
    fakeServer.previews.set(PARTY_ID, preview({
      status: 'requested',
      requestExpiresAt: requestLapse(),
    }))
    openLink()
    await screen.findByText('Waiting for Anna…')

    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited' }))
    act(() => usePartyStore.getState().receiveNotice(PARTY_ID, 'admitted'))

    await userEvent.click(await screen.findByRole('button', { name: 'Join' }))

    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    await waitFor(() => expect(controller.playHere).toHaveBeenCalledOnce())
    expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/join`)).toHaveLength(1)
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
  })

  it('reads the standing again when the host declines a waiting request', async () => {
    fakeServer.previews.set(PARTY_ID, preview({
      status: 'requested',
      requestExpiresAt: requestLapse(),
    }))
    openLink()
    await screen.findByText('Waiting for Anna…')

    fakeServer.previews.set(PARTY_ID, preview({ status: 'barred', barSource: 'declined_by_host' }))
    act(() => usePartyStore.getState().receiveNotice(PARTY_ID, 'declined'))

    expect(await screen.findByText('The host declined your request to join. Ask the host to invite you by name.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cancel request' })).toBeNull()
  })

  it('reads the standing again when a waiting request lapses', async () => {
    fakeServer.previews.set(PARTY_ID, preview({
      status: 'requested',
      requestExpiresAt: requestLapse(100),
    }))
    openLink()
    await screen.findByText('Waiting for Anna…')

    fakeServer.previews.set(PARTY_ID, preview({ status: 'can_ask' }))

    expect(await screen.findByRole('button', { name: 'Ask to join' })).toBeInTheDocument()
  })

  it.each([
    ['declined_by_host', 'The host declined your request to join. Ask the host to invite you by name.'],
    ['removed_by_host', 'The host removed you from the party. Ask the host to invite you again.'],
    ['removed_by_administrator', 'An administrator removed you from the party. Ask an administrator before you join again.'],
  ] as const)('tells a user kept out by %s why, with no way in', async (barSource, message) => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'barred', barSource }))
    openLink()

    expect(await screen.findByText(message)).toBeInTheDocument()
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('says the party has ended, and opens the recap for someone who took part', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'ended', recap: true }))
    openLink()

    expect(await screen.findByText('This party has ended.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'See what played' }))

    expect(usePartyViewStore.getState().recap).toEqual({
      sessionId: PARTY_ID,
      endedByAdministrator: false,
    })
    expect(useContextPanelStore.getState().showsParty).toBe(true)
  })

  it('says an administrator ended the party, with no recap for someone who never took part', async () => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'ended', endedByAdministrator: true }))
    openLink()

    expect(await screen.findByText('An administrator ended this party.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'See what played' })).toBeNull()
  })

  it('says a link that leads nowhere does not work', async () => {
    fakeServer.previews.set(PARTY_ID, 'missing')
    openLink()

    expect(await screen.findByText('This party link does not work. Ask the host to send it again.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull()
  })

  it.each(PARTY_REFUSAL_CODES)('shows the message of %s when the party refuses the join', async code => {
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited' }))
    fakeServer.refusals.set(`POST /api/party/sessions/${PARTY_ID}/join`, code)
    openLink()

    await userEvent.click(await screen.findByRole('button', { name: 'Join' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(i18n.t(`party.entry.refusal.${code}`))
    expect(controller.playHere).not.toHaveBeenCalled()
    expect(usePartyStore.getState().sessionId).toBeNull()
  })

  it('asks before leaving the party the user is in, and joins only once they agree', async () => {
    act(() => usePartyStore.getState().follow(OTHER_PARTY_ID))
    fakeServer.previews.set(PARTY_ID, preview({ status: 'invited' }))
    openLink()

    await userEvent.click(await screen.findByRole('button', { name: 'Join' }))
    const prompt = screen.getByRole('dialog', { name: 'Leave the party to join this one?' })
    await userEvent.click(within(prompt).getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).toBeNull()
    expect(fakeServer.requests.filter(request => request.method === 'POST')).toEqual([])
    expect(usePartyStore.getState().sessionId).toBe(OTHER_PARTY_ID)

    await userEvent.click(screen.getByRole('button', { name: 'Join' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Leave and join' }))

    await waitFor(() => expect(usePartyStore.getState().sessionId).toBe(PARTY_ID))
    expect(fakeServer.requests.filter(request => request.method === 'POST').map(request => request.url)).toEqual([
      `/api/party/sessions/${OTHER_PARTY_ID}/leave`,
      `/api/party/sessions/${PARTY_ID}/join`,
    ])
    expect(audioService.resumeContextIfNeeded).toHaveBeenCalledOnce()
    expect(controller.playHere).toHaveBeenCalledOnce()
  })
})
