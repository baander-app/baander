import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, renderHook, waitFor } from '@testing-library/react'
import { createElement, type ReactNode } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { PARTY_ID, partyState } from '@/features/party/__tests__/party-fixtures'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { usePartyStore } from '@/features/party/stores/party-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { spokenTime } from '@/features/player/stores/player-time-tracker'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { spokenItem } from '@/features/session/__tests__/spoken-item-fixture'
// The app's entry loads the translation catalogue before any playback starts.
import '@/shared/i18n'
import { useMediaSession } from '../use-media-session'

const http = vi.hoisted(() => ({ get: vi.fn() }))
const request = vi.hoisted(() => vi.fn())

vi.mock('@/shared/api-client/axios-instance', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
  AXIOS_INSTANCE: http,
}))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: request,
}))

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
const initialRadio = useRadioStore.getState()
const initialVideo = useVideoPresentation.getState()

/** Presses a control of the operating system; false when the page has taken it away. */
function press(action: MediaSessionAction, details: Partial<MediaSessionActionDetails> = {}): boolean {
  const handler = controls.setActionHandler.mock.calls.findLast(([name]) => name === action)?.[1] as MediaSessionActionHandler | null | undefined
  act(() => handler?.({ action, ...details }))
  return handler != null
}

function watchFilm(values: Partial<ReturnType<typeof useVideoPresentation.getState>> = {}) {
  act(() => {
    useVideoPresentation.getState().select('videoFilm00000000001')
    useVideoPresentation.getState().publish({
      presented: { videoId: 'videoFilm00000000001', title: 'Solaris', artwork: 'https://images.baander.app/solaris.jpg' },
      state: 'playing',
      currentTime: 600,
      duration: 9_960,
      ...values,
    })
  })
}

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
  controls.playbackState = 'none'
  controls.setActionHandler.mockClear()
  controls.setPositionState.mockClear()
  request.mockReset().mockResolvedValue(undefined)
  act(() => {
    usePlayerStore.setState({ currentTrack: { publicId: 'songPersonal000000001', title: 'Personal song', artistName: 'Someone' } })
  })
})

afterEach(() => {
  cleanup()
  setPartyPlaybackHold(null)
  usePartyStore.getState().reset()
  usePlayerStore.setState(initialPlayer, true)
  useRadioStore.setState(initialRadio, true)
  useVideoPresentation.setState(initialVideo, true)
  useSpokenStore.getState().close()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  Reflect.deleteProperty(navigator, 'mediaSession')
})

describe('the media controls for a book', () => {
  const book = spokenItem([600, 600], [
    { title: 'The harbour', start: 0, end: 400 },
    { title: 'Low tide', start: 400, end: 1200 },
  ])

  function openBook(time: number, isPlaying = true) {
    act(() => {
      useSpokenStore.getState().show(book)
      useSpokenStore.getState().observe({ isPlaying, rate: 1.5, heardAt: Date.now() })
      spokenTime.update(time)
    })
  }

  it('show the chapter with its time, and the song again after the book', () => {
    renderMediaSession()
    openBook(100)
    expect(controls.metadata).toMatchObject({ title: 'The harbour', artist: 'Ellen Winther', album: 'The Lighthouse Keeper' })
    expect(controls.playbackState).toBe('playing')
    expect(controls.setPositionState).toHaveBeenLastCalledWith({ duration: 400, playbackRate: 1.5, position: 100 })

    act(() => { spokenTime.update(450) })
    expect(controls.metadata).toMatchObject({ title: 'Low tide' })
    expect(controls.setPositionState).toHaveBeenLastCalledWith({ duration: 800, playbackRate: 1.5, position: 50 })

    act(() => { useSpokenStore.getState().close() })
    expect(controls.metadata).toMatchObject({ title: 'Personal song' })
    expect(controls.playbackState).toBe('paused')
  })

  it('move by chapter and skip 30 seconds ahead and 15 back, and leave the songs alone', () => {
    const playNext = vi.fn()
    usePlayerStore.setState({ playNext, playPrevious: playNext })
    renderMediaSession()
    openBook(100)

    press('nexttrack')
    press('previoustrack')
    press('seekforward')
    press('seekbackward')
    press('seekto', { seekTime: 200 })
    expect(request.mock.calls.map(([intent]) => intent)).toEqual([400, 0, 30, 15, 200].map(position => ({ action: 'seek', position })))
    expect(playNext).not.toHaveBeenCalled()

    press('pause')
    expect(request).toHaveBeenLastCalledWith({ action: 'pause' })
  })

  it('give a headset no next button in an item without chapters', () => {
    renderMediaSession()
    act(() => { useSpokenStore.getState().show(spokenItem([600])) })

    expect(controls.metadata).toMatchObject({ title: 'The Lighthouse Keeper', album: '' })
    expect(press('nexttrack')).toBe(false)
  })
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

describe('the media controls during a film', () => {
  it('show the film while this tab plays it, and the personal track again after', () => {
    renderMediaSession()
    watchFilm()

    expect(controls.metadata).toMatchObject({ title: 'Solaris', artist: '', artwork: [{ src: 'https://images.baander.app/solaris.jpg' }] })
    expect(controls.playbackState).toBe('playing')
    expect(controls.setPositionState).toHaveBeenLastCalledWith({ duration: 9_960, playbackRate: 1, position: 600 })

    act(() => useVideoPresentation.getState().publish({ state: 'paused', currentTime: 601 }))
    expect(controls.playbackState).toBe('paused')
    expect(controls.setPositionState).toHaveBeenLastCalledWith({ duration: 9_960, playbackRate: 1, position: 601 })

    act(() => useVideoPresentation.getState().publish({ presented: null }))
    expect(controls.metadata).toMatchObject({ title: 'Personal song' })
  })

  it('fetch a first-party picture as the signed-in member', async () => {
    renderMediaSession()
    watchFilm({ presented: { videoId: 'videoFilm00000000001', title: 'Solaris', artwork: '/api/movies/solaris/backdrop' } })

    expect(controls.metadata?.artwork).toEqual([])
    await waitFor(() => expect(controls.metadata?.artwork).toEqual([{ src: 'blob:party-artwork' }]))
    expect(controls.metadata).toMatchObject({ title: 'Solaris' })
  })

  it('leave the personal track while the film plays on another device', () => {
    renderMediaSession()
    act(() => useVideoPresentation.getState().publish({
      presented: { videoId: 'videoFilm00000000001', title: 'Solaris', artwork: null },
    }))

    expect(controls.metadata).toMatchObject({ title: 'Personal song' })
  })

  it.each([
    { action: 'pause', intent: { action: 'pause' } },
    { action: 'stop', intent: { action: 'pause' } },
    { action: 'play', intent: { action: 'play' } },
    { action: 'previoustrack', intent: { action: 'seek', position: 0 } },
    { action: 'seekto', details: { seekTime: 1_200 }, intent: { action: 'seek', position: 1_200 } },
    { action: 'seekforward', intent: { action: 'seek', position: 610 } },
    { action: 'seekbackward', details: { seekOffset: 30 }, intent: { action: 'seek', position: 570 } },
  ] as Array<{ action: MediaSessionAction, details?: Partial<MediaSessionActionDetails>, intent: unknown }>)(
    'send $action to the film', ({ action, details, intent }) => {
      renderMediaSession()
      watchFilm()

      press(action, details)

      expect(request.mock.calls).toEqual([[intent]])
    })

  it('count a skip from the target of the one under way, within the film', () => {
    renderMediaSession()
    watchFilm({ currentTime: 9_945 })

    press('seekforward')
    expect(controls.setPositionState).toHaveBeenLastCalledWith({ duration: 9_960, playbackRate: 1, position: 9_955 })
    press('seekforward')

    expect(request.mock.calls).toEqual([[{ action: 'seek', position: 9_955 }], [{ action: 'seek', position: 9_960 }]])
  })

  it('offer no next track, which would end the film, and offer it again for the music after', () => {
    renderMediaSession()
    watchFilm()
    expect(press('nexttrack')).toBe(false)

    act(() => useVideoPresentation.getState().publish({ presented: null }))
    expect(press('nexttrack')).toBe(true)
  })

  it('show the radio while it plays over a film', () => {
    renderMediaSession()
    watchFilm()
    act(() => useRadioStore.setState({ activeStation: { publicId: 'station00000000000001', name: 'Radio Paradise', logo: null } as never, isPlaying: true }))
    expect(controls.metadata).toMatchObject({ title: 'Radio Paradise' })

    act(() => useRadioStore.setState({ isPlaying: false }))
    expect(controls.metadata).toMatchObject({ title: 'Solaris' })
  })
})

describe('the media controls during a watch party', () => {
  it('count a skip from the position of the party video', () => {
    const seekTo = vi.fn()
    usePlayerStore.setState({ seekTo })
    renderMediaSession()
    act(() => {
      usePartyStore.getState().follow(PARTY_ID)
      usePartyStore.getState().applyState(arrivalParty())
      setPartyPlaybackHold({ partyId: PARTY_ID, takes: 'video' })
      useVideoPresentation.getState().publish({ currentTime: 600, duration: 9_960 })
    })

    press('seekforward')

    expect(seekTo).toHaveBeenCalledWith(610)
  })
})
