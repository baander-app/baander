import { act, cleanup, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import { PartyAnnouncer } from '../PartyAnnouncer'
import { PartyChip } from '../PartyChip'
import { PartyPanel } from '../PartyPanel'
import { PartySheet } from '../PartySheet'
import {
  BEN_ID,
  CLEO_ID,
  HOST_ID,
  PARTY_ID,
  fakeServer,
  member,
  playingParty,
  renderWithClient,
  setWindowWidth,
  signIn,
} from './party-panel-harness'

const toasts = vi.hoisted(() => ({ toast: vi.fn() }))

vi.mock('sonner', () => ({ toast: toasts.toast }))
vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')
  return {
    useAuthStore: create<{ user: { publicId: string } | null; principalSessionId: string | null }>()(() => ({
      user: null,
      principalSessionId: null,
    })),
  }
})

type ToastAction = { label: string; onClick: () => void }

function toastCalls(): Array<{ text: string; action: ToastAction | undefined }> {
  return toasts.toast.mock.calls.map(([text, options]) => ({
    text: text as string,
    action: (options as { action?: ToastAction } | undefined)?.action,
  }))
}

function follow(party: PartySessionResource) {
  act(() => {
    usePartyStore.getState().follow(party.publicId)
    usePartyStore.getState().applyState(party)
    usePartyStore.getState().setConnected(true)
  })
}

function apply(party: PartySessionResource) {
  act(() => {
    usePartyStore.getState().applyState(party)
  })
}

function liveRegion(): HTMLElement {
  const region = document.querySelector<HTMLElement>('[aria-live="polite"]')
  if (region === null) {
    throw new Error('No live region')
  }
  return region
}

const CLEO_REQUEST = {
  userId: CLEO_ID,
  displayName: 'Cleo',
  requestedAt: '2026-12-12T19:58:00+00:00',
  expiresAt: '2026-12-12T20:13:00+00:00',
}

beforeEach(() => {
  fakeServer.reset()
  setWindowWidth(1280)
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
  usePartyStore.getState().reset()
  usePartyViewStore.getState().reset()
  useAuthStore.setState({ user: null })
})

describe('party announcements', () => {
  it.each([
    { width: 1280, opens: 'the panel' },
    { width: 1023, opens: 'the sheet' },
  ])('raises the chip\'s count and a toast for a join request while the party is off screen; the toast opens $opens', async ({ width }) => {
    setWindowWidth(width)
    signIn(HOST_ID)
    follow(playingParty({ revision: 2 }))
    renderWithClient(<><PartyAnnouncer /><PartyChip /><PartySheet /></>)
    const chip = await screen.findByRole('button', { name: 'Open the party, 2 members' })
    await waitFor(() => expect(fakeServer.sent('GET', `/api/party/sessions/${PARTY_ID}/requests/`).length).toBeGreaterThan(0))

    fakeServer.joinRequests = [CLEO_REQUEST]
    act(() => {
      usePartyStore.getState().receiveNotice(PARTY_ID, 'join_request')
    })

    await waitFor(() => expect(chip).toHaveAccessibleName('Open the party, 2 members, 1 person asks to join'))
    await waitFor(() => expect(toastCalls()).toEqual([{
      text: 'Cleo asks to join the party.',
      action: { label: 'Show', onClick: expect.any(Function) },
    }]))

    act(() => {
      toastCalls()[0].action?.onClick()
    })

    expect(screen.queryByRole('button', { name: /Open the party/ })).not.toBeInTheDocument()
    if (width < 1024) {
      expect(await screen.findByRole('dialog', { name: 'Party' })).toBeInTheDocument()
      expect(useContextPanelStore.getState().showsParty).toBe(false)
    } else {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
      expect(useContextPanelStore.getState()).toMatchObject({ isOpen: true, showsParty: true })
    }
  })

  it('announces a join request in the live region instead of a toast while the party is on screen', async () => {
    signIn(HOST_ID)
    follow(playingParty({ revision: 2 }))
    act(() => {
      useContextPanelStore.getState().openParty()
    })
    renderWithClient(<PartyAnnouncer />)
    await waitFor(() => expect(fakeServer.sent('GET', `/api/party/sessions/${PARTY_ID}/requests/`).length).toBeGreaterThan(0))

    fakeServer.joinRequests = [CLEO_REQUEST]
    act(() => {
      usePartyStore.getState().receiveNotice(PARTY_ID, 'join_request')
    })

    await waitFor(() => expect(liveRegion()).toHaveTextContent('Cleo asks to join the party.'))
    expect(toasts.toast).not.toHaveBeenCalled()
  })

  it('announces joins, leaves, stepping out and the start of a countdown, and stays quiet through sync changes', async () => {
    signIn(BEN_ID)
    const before = playingParty({ revision: 2 })
    follow(before)
    renderWithClient(<PartyAnnouncer />)
    expect(liveRegion()).toHaveTextContent('')

    const withCleo = { ...before, revision: 3, members: [...before.members ?? [], member(CLEO_ID, 'Cleo')] }
    apply(withCleo)
    expect(liveRegion()).toHaveTextContent('Cleo joined the party.')

    apply({
      ...withCleo,
      revision: 4,
      members: [
        member(HOST_ID, 'Anna', { syncHealth: 'catching_up' }),
        member(BEN_ID, 'Ben', { syncHealth: 'buffering' }),
        member(CLEO_ID, 'Cleo', { syncHealth: 'buffering' }),
      ],
    })
    expect(liveRegion()).toHaveTextContent('Cleo joined the party.')

    apply({
      ...withCleo,
      revision: 5,
      members: [member(HOST_ID, 'Anna'), member(BEN_ID, 'Ben'), member(CLEO_ID, 'Cleo', { state: 'stepped_out' })],
    })
    expect(liveRegion()).toHaveTextContent('Cleo stepped out.')

    act(() => {
      usePartyStore.getState().receiveMemberEvent({ sessionId: PARTY_ID, action: 'leave', userId: CLEO_ID, reason: 'left' })
    })
    expect(liveRegion()).toHaveTextContent('Cleo left the party.')

    act(() => {
      usePartyStore.getState().receiveMemberEvent({ sessionId: PARTY_ID, action: 'leave', userId: HOST_ID, reason: 'removed' })
    })
    expect(liveRegion()).toHaveTextContent('Anna was removed from the party.')

    apply({
      ...withCleo,
      revision: 6,
      playbackState: 'playing',
      stateDeadlineKind: 'countdown',
      serverTime: '2026-12-12T20:00:00.000+00:00',
      stateDeadlineAt: '2026-12-12T20:00:10.000+00:00',
    })
    expect(liveRegion()).toHaveTextContent('Sicario starts in 10 seconds.')
    expect(toasts.toast).not.toHaveBeenCalled()
  })

  it('tells everyone in a toast that an administrator removed a member, without naming the administrator', async () => {
    signIn(HOST_ID)
    follow(playingParty({ revision: 2 }))
    renderWithClient(<PartyAnnouncer />)

    act(() => {
      usePartyStore.getState().receiveMemberEvent({ sessionId: PARTY_ID, action: 'leave', userId: BEN_ID, reason: 'removed_by_administrator' })
    })

    expect(toastCalls()).toEqual([{ text: 'An administrator removed Ben from the party.', action: undefined }])
    expect(liveRegion()).toHaveTextContent('')
  })

  it('opens the recap of a party an administrator ended, saying who ended it only as an administrator', async () => {
    signIn(BEN_ID)
    follow(playingParty({ revision: 2 }))
    renderWithClient(<><PartyAnnouncer /><PartyPanel /></>)

    act(() => {
      usePartyStore.getState().receiveNotice(PARTY_ID, 'party_ended_by_administrator')
    })

    expect(await screen.findByRole('heading', { name: 'An administrator ended the party.' })).toBeInTheDocument()
    expect(liveRegion()).toHaveTextContent('An administrator ended the party.')
    expect(useContextPanelStore.getState()).toMatchObject({ isOpen: true, showsParty: true })
    await waitFor(() => expect(fakeServer.sent('GET', `/api/party/sessions/${PARTY_ID}/recap`)).toHaveLength(1))
  })
})
