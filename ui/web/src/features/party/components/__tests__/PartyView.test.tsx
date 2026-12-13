import { act, cleanup, renderHook, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { ContextPanel } from '@/features/layout/components/ContextPanel'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useLayoutPreferences } from '@/features/settings/hooks/use-layout-preferences'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import { PartyChip } from '../PartyChip'
import { PartySheet } from '../PartySheet'
import { BEN_ID, playingParty, renderWithClient, setWindowWidth, signIn } from './party-panel-harness'

const http = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    AXIOS_INSTANCE: http,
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
vi.mock('@/features/layout/components/QueueTab', () => ({ QueueTab: () => <p>Play queue</p> }))
vi.mock('@/features/layout/components/LyricsTab', () => ({ LyricsTab: () => <p>Song lyrics</p> }))
vi.mock('@/features/layout/components/DetailsTab', () => ({ DetailsTab: () => <p>Track details</p> }))
vi.mock('@/features/layout/components/PlayerBar', () => ({ PlayerBar: () => null }))

function inParty() {
  signIn(BEN_ID)
  act(() => {
    usePartyStore.getState().follow(playingParty().publicId)
    usePartyStore.getState().applyState(playingParty())
    usePartyStore.getState().setConnected(true)
  })
}

beforeEach(() => {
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

describe('where the party opens', () => {
  it('saves the tab shown before the party tab when the layout is saved with the party tab open', async () => {
    http.put.mockResolvedValue({ data: { data: { version: 2 } } })
    act(() => {
      useContextPanelStore.setState({ isOpen: true, mode: 'expanded', activeTab: 'lyrics' })
    })
    inParty()
    renderWithClient(<ContextPanel />)

    await userEvent.click(screen.getByRole('tab', { name: 'Party' }))
    expect(screen.getByRole('tab', { name: 'Party' })).toHaveAttribute('aria-selected', 'true')
    expect(await screen.findByText('Watch party')).toBeInTheDocument()

    const { result } = renderHook(() => useLayoutPreferences())
    act(() => {
      useContextPanelStore.getState().setMode('compact')
      result.current.pushToServer(useContextPanelStore.getState())
    })

    await waitFor(() => expect(http.put).toHaveBeenCalledWith(
      '/api/user/layout-preferences/',
      { payload: { mode: 'compact', activeTab: 'lyrics' }, version: 0 },
      expect.anything(),
    ), { timeout: 2_000 })
    expect(screen.getByRole('tab', { name: 'Party' })).toHaveAttribute('aria-selected', 'true')

    await userEvent.click(screen.getByRole('tab', { name: 'Queue' }))
    expect(screen.getByText('Play queue')).toBeInTheDocument()
    expect(useContextPanelStore.getState()).toMatchObject({ activeTab: 'queue', showsParty: false })
  })

  it('shows no party tab outside a party', () => {
    act(() => {
      useContextPanelStore.setState({ isOpen: true, mode: 'expanded' })
    })
    renderWithClient(<ContextPanel />)

    expect(screen.getByRole('tab', { name: 'Queue' })).toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: 'Party' })).not.toBeInTheDocument()
  })

  it('opens as a sheet at 1023 pixels wide', async () => {
    setWindowWidth(1023)
    inParty()
    renderWithClient(<><ContextPanel /><PartySheet /><PartyChip /></>)

    await userEvent.click(screen.getByRole('button', { name: 'Open the party, 2 members' }))

    const sheet = await screen.findByRole('dialog', { name: 'Party' })
    expect(sheet).toHaveTextContent('Watch party')
    expect(screen.queryByRole('tab', { name: 'Party' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Open the party/ })).not.toBeInTheDocument()
  })

  it('opens in the context panel at 1024 pixels wide', async () => {
    setWindowWidth(1024)
    inParty()
    renderWithClient(<><ContextPanel /><PartySheet /><PartyChip /></>)

    await userEvent.click(screen.getByRole('button', { name: 'Open the party, 2 members' }))

    expect(await screen.findByRole('tab', { name: 'Party' })).toHaveAttribute('aria-selected', 'true')
    expect(screen.getByRole('tabpanel')).toHaveTextContent('Watch party')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Open the party/ })).not.toBeInTheDocument()
  })
})
