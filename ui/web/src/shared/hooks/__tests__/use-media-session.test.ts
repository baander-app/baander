import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, renderHook, waitFor } from '@testing-library/react'
import { createElement, type ReactNode } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { PARTY_ID, partyState } from '@/features/party/__tests__/party-fixtures'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { usePartyStore } from '@/features/party/stores/party-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
// The app's entry loads the translation catalogue before any playback starts.
import '@/shared/i18n'
import { useMediaSession } from '../use-media-session'

const http = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
  AXIOS_INSTANCE: http,
}))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

/** What the page told the operating system's media controls to show. */
class ShownMetadata {
  title: string
  artist: string
  album: string
  artwork: MediaImage[]

  constructor(init: MediaMetadataInit) {
    this.title = init.title ?? ''
    this.artist = init.artist ?? ''
    this.album = init.album ?? ''
    this.artwork = [...(init.artwork ?? [])]
  }
}

const controls = {
  metadata: null as ShownMetadata | null,
  playbackState: 'none' as MediaSessionPlaybackState,
  setActionHandler: vi.fn(),
  setPositionState: vi.fn(),
}

const initialPlayer = usePlayerStore.getState()

function renderMediaSession() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => createElement(QueryClientProvider, { client }, children)
  return renderHook(() => useMediaSession(), { wrapper })
}

function arrivalParty(kind: 'watch_party' | 'jam' = 'watch_party') {
  return partyState({
    kind,
    queue: [{
      publicId: 'itemArrival0000000001',
      mediaKind: kind === 'jam' ? 'song' : 'video',
      mediaId: 'videoArrival000000001',
      state: 'queued',
      title: 'Arrival',
      subtitle: kind === 'jam' ? 'Jóhann Jóhannsson' : null,
      addedBy: null,
      addedByName: null,
    }],
  })
}

beforeEach(() => {
  Object.defineProperty(navigator, 'mediaSession', { configurable: true, value: controls })
  vi.stubGlobal('MediaMetadata', ShownMetadata)
  vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:party-artwork')
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined)
  http.get.mockResolvedValue({ data: new Blob(['artwork']) })
  controls.metadata = null
  act(() => {
    usePlayerStore.setState({ currentTrack: { publicId: 'songPersonal000000001', title: 'Personal song', artistName: 'Someone' } })
  })
})

afterEach(() => {
  cleanup()
  setPartyPlaybackHold(null)
  usePartyStore.getState().reset()
  usePlayerStore.setState(initialPlayer, true)
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  Reflect.deleteProperty(navigator, 'mediaSession')
})

describe('the media controls during a party', () => {
  it('show the watch party item while the party plays here, and the personal track again after', async () => {
    renderMediaSession()
    expect(controls.metadata).toMatchObject({ title: 'Personal song', artist: 'Someone' })

    act(() => {
      usePartyStore.getState().follow(PARTY_ID)
      usePartyStore.getState().applyState(arrivalParty())
      setPartyPlaybackHold({ partyId: PARTY_ID, takes: 'video' })
    })

    expect(controls.metadata).toMatchObject({ title: 'Arrival', album: 'Watch party' })
    await waitFor(() => expect(controls.metadata?.artwork).toEqual([{ src: 'blob:party-artwork' }]))
    expect(http.get).toHaveBeenCalledWith(
      `/api/party/sessions/${PARTY_ID}/items/itemArrival0000000001/artwork`,
      expect.objectContaining({ responseType: 'blob' }),
    )

    act(() => {
      usePlayerStore.setState({ currentTrack: { publicId: 'songPersonal000000002', title: 'Next personal song' } })
    })
    expect(controls.metadata).toMatchObject({ title: 'Arrival' })

    act(() => {
      setPartyPlaybackHold(null)
    })

    expect(controls.metadata).toMatchObject({ title: 'Next personal song' })
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:party-artwork')
  })

  it('shows the personal track album cover from authenticated bytes', async () => {
    act(() => {
      usePlayerStore.setState({
        currentTrack: {
          publicId: 'songPersonal000000002',
          title: 'Personal song',
          artistName: 'Someone',
          albumPublicId: 'albumCover0000000001',
        },
      })
    })
    renderMediaSession()
    await waitFor(() => expect(controls.metadata?.artwork).toEqual([
      { src: 'blob:party-artwork', sizes: '512x512' },
    ]))
    expect(http.get).toHaveBeenCalledWith(
      '/api/albums/albumCover0000000001/cover?preset=small',
      expect.objectContaining({ responseType: 'blob' }),
    )
  })

  it('show a jam song with its artist', () => {
    renderMediaSession()

    act(() => {
      usePartyStore.getState().follow(PARTY_ID)
      usePartyStore.getState().applyState(arrivalParty('jam'))
      setPartyPlaybackHold({ partyId: PARTY_ID, takes: 'song' })
    })

    expect(controls.metadata).toMatchObject({ title: 'Arrival', artist: 'Jóhann Jóhannsson', album: 'Jam' })
  })

  it('keep the personal track while the party plays on another device', () => {
    renderMediaSession()

    act(() => {
      usePartyStore.getState().follow(PARTY_ID)
      usePartyStore.getState().applyState(arrivalParty())
    })

    expect(controls.metadata).toMatchObject({ title: 'Personal song' })
  })
})
