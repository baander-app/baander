import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import type { PartyRecapResourceItemsItem } from '@/shared/api-client/gen/endpoints'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import { PartyPanel } from '../PartyPanel'
import { BEN_ID, HOST_ID, PARTY_ID, fakeServer, renderWithClient, setWindowWidth } from './party-panel-harness'

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

function song(publicId: string, title: string, overrides: Partial<PartyRecapResourceItemsItem> = {}): PartyRecapResourceItemsItem {
  return {
    publicId,
    mediaKind: 'song',
    mediaId: `song${publicId.slice(-17)}`,
    state: 'played',
    title,
    subtitle: 'Röyksopp',
    addedBy: HOST_ID,
    addedByName: 'Anna',
    ...overrides,
  }
}

function item(title: string): HTMLElement {
  return screen.getByText(title).closest('li') as HTMLElement
}

function showRecap(endedByAdministrator = false) {
  act(() => {
    usePartyViewStore.getState().showRecap({ sessionId: PARTY_ID, endedByAdministrator })
    useContextPanelStore.getState().openParty()
  })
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
})

describe('party recap', () => {
  it('saves a jam as a playlist and marks the songs the playlist left out as unavailable', async () => {
    fakeServer.recap = {
      publicId: PARTY_ID,
      kind: 'jam',
      endedAt: '2026-12-12T23:00:00+00:00',
      items: [
        song('itemEple0000000000001', 'Eple'),
        song('itemSparks00000000002', 'Sparks', { state: 'skipped', addedBy: BEN_ID, addedByName: 'Ben' }),
        song('itemRemind0000000003', 'Remind Me'),
        song('itemGone00000000000004', 'Gone', { mediaId: null, addedBy: null, addedByName: 'Dana' }),
      ],
    }
    fakeServer.playlist = {
      playlistId: 'playlistJam0000000001',
      saved: ['itemEple0000000000001', 'itemSparks00000000002'],
      unavailable: ['itemRemind0000000003', 'itemGone00000000000004'],
    }
    showRecap()
    renderWithClient(<PartyPanel />)

    expect(await screen.findByRole('heading', { name: 'The party has ended.' })).toBeInTheDocument()
    expect(await screen.findByText('Eple')).toBeInTheDocument()
    expect(within(item('Sparks')).getByText('Skipped')).toBeInTheDocument()
    expect(within(item('Sparks')).getByText('Added by Ben')).toBeInTheDocument()
    expect(within(item('Gone')).getByText('Unavailable')).toBeInTheDocument()
    expect(within(item('Gone')).getByText('Added by Dana, a former member')).toBeInTheDocument()
    expect(within(item('Remind Me')).queryByText('Unavailable')).not.toBeInTheDocument()

    const name = screen.getByRole('textbox', { name: 'Playlist name' })
    await userEvent.clear(name)
    await userEvent.type(name, 'Friday jam')
    await userEvent.click(screen.getByRole('button', { name: 'Save as playlist' }))

    await waitFor(() => expect(fakeServer.sent('POST', `/api/party/sessions/${PARTY_ID}/recap/playlist`)).toEqual([
      expect.objectContaining({ body: { name: 'Friday jam' } }),
    ]))
    expect(await screen.findByText('Saved 2 songs as a playlist. 2 songs are not in your libraries, so the playlist leaves them out.')).toBeInTheDocument()
    expect(within(item('Remind Me')).getByText('Unavailable')).toBeInTheDocument()
    expect(within(item('Eple')).queryByText('Unavailable')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Save as playlist' })).not.toBeInTheDocument()
  })

  it('offers no playlist for a watch party, says an administrator ended it, and closes', async () => {
    fakeServer.recap = {
      publicId: PARTY_ID,
      kind: 'watch_party',
      endedAt: '2026-12-12T23:00:00+00:00',
      items: [song('itemArrival0000000001', 'Arrival', { mediaKind: 'video', subtitle: null })],
    }
    showRecap(true)
    renderWithClient(<PartyPanel />)

    expect(await screen.findByRole('heading', { name: 'An administrator ended the party.' })).toBeInTheDocument()
    expect(await screen.findByText('Arrival')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Save as playlist' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Close' }))

    expect(usePartyViewStore.getState().recap).toBeNull()
    expect(useContextPanelStore.getState().showsParty).toBe(false)
    expect(screen.getByText('You are not in a party.')).toBeInTheDocument()
  })
})
