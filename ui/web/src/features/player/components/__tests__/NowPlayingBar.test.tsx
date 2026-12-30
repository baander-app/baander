import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { NowPlayingBar } from '../NowPlayingBar'
import { usePlayerStore } from '../../stores/player-store'
import { updateTime } from '../../stores/player-time-tracker'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import type { RadioStation } from '@/features/radio/api/radio-api'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import '@/shared/i18n'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '@/features/party/services/party-playback-controller'
import { usePartyPlaybackStore } from '@/features/party/stores/party-playback-store'
import { usePartyStore } from '@/features/party/stores/party-store'
import { PARTY_ID, partyState } from '@/features/party/__tests__/party-fixtures'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'

vi.mock('@/shared/components/cover-art', () => ({ CoverArt: () => null }))
vi.mock('@/features/radio/components/RadioPlayerBar', () => ({ RadioPlayerBar: () => <div data-testid="radio-bar" /> }))
vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({
  PlaybackDestinationSelector: ({ compact }: { compact?: boolean }) => <span data-testid="destination" data-compact={compact} />,
}))
vi.mock('@/features/session/components/UnansweredDevice', () => ({ UnansweredDevice: () => <span data-testid="unanswered-device" /> }))
// The chip and Invite people have their own tests; here they only mark where the bar mounts them.
vi.mock('@/features/party/components/PartyChip', () => ({
  PartyChip: ({ kind }: { kind: string }) => <span data-testid="party-chip" data-kind={kind} />,
}))
vi.mock('@/features/party/components/PartyInviteButton', () => ({
  PartyInviteButton: ({ kind, playback }: { kind: string; playback: () => unknown }) => (
    <output data-testid="party-invite" data-kind={kind} onClick={event => {
      event.currentTarget.textContent = JSON.stringify(playback())
    }} />
  ),
}))

const initialPlayer = usePlayerStore.getInitialState()
const station: RadioStation = {
  publicId: 'station', sourceId: 'source', externalId: 'external', name: 'Station', country: 'DK',
  language: null, genres: [], tags: [], streams: [], logo: null, website: null, lastCheckedAt: null,
  createdAt: '2026-11-01T00:00:00Z', updatedAt: '2026-11-01T00:00:00Z',
}
const initialRadio = useRadioStore.getInitialState()
const setVolume = vi.fn()
const toggleMute = vi.fn()

beforeEach(() => {
  vi.clearAllMocks()
  useRadioStore.setState({ activeStation: null })
  usePlayerStore.setState({ ...initialPlayer, currentTrack: { publicId: 'song', title: 'Song', available: true },
    volume: 70, muted: true, duration: 30, setVolume, toggleMute }, true)
})

afterEach(() => {
  cleanup()
  usePlayerStore.setState(initialPlayer, true)
  useRadioStore.setState(initialRadio, true)
})

describe('a page that takes the room of the bar', () => {
  afterEach(() => useContextPanelStore.getState().setYieldsRoom(false))

  it('has the bar away, and what it says of the playback is still announced', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    expect(screen.getByRole('button', { name: 'Play' })).toBeVisible()

    act(() => useContextPanelStore.getState().setYieldsRoom(true))
    expect(screen.queryByRole('button', { name: 'Play' })).toBeNull()
    expect(screen.queryByRole('slider', { name: 'Volume' })).toBeNull()
    expect(screen.getByTestId('unanswered-device')).toBeInTheDocument()
    act(() => usePlayerStore.setState({ playbackRecovery: 'reconnecting' }))
    expect(screen.getByRole('status')).toHaveTextContent('Reconnecting')

    act(() => useContextPanelStore.getState().setYieldsRoom(false))
    expect(screen.getByRole('button', { name: 'Play' })).toBeVisible()
  })
})

describe('player volume control', () => {
  it('displays a local drag draft and submits one unmuted volume command on release', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    const thumb = screen.getByRole('slider', { name: 'Volume' })
    const slider = thumb.closest('[data-slot="slider"]') as HTMLElement
    vi.spyOn(slider, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 100 } as DOMRect)
    slider.setPointerCapture = vi.fn()
    slider.hasPointerCapture = vi.fn(() => true)
    slider.releasePointerCapture = vi.fn()
    const pointer = (type: string, clientX: number) => {
      const event = new Event(type, { bubbles: true })
      Object.assign(event, { clientX, pointerId: 1, button: 0 })
      fireEvent(slider, event)
    }
    pointer('pointerdown', 10)
    pointer('pointermove', 20)
    pointer('pointermove', 40)
    expect(setVolume).not.toHaveBeenCalled()
    expect(thumb).toHaveAttribute('aria-valuenow', '40')
    act(() => usePlayerStore.setState({ volume: 25, muted: false }))
    expect(thumb).toHaveAttribute('aria-valuenow', '40')
    pointer('pointerup', 40)
    expect(setVolume).toHaveBeenCalledExactlyOnceWith(40)
    expect(toggleMute).not.toHaveBeenCalled()
    // The store's action is replaced here, so nothing holds the requested volume: the report shows again.
    expect(thumb).toHaveAttribute('aria-valuenow', '25')
    expect(screen.getByTestId('destination')).toHaveAttribute('data-compact', 'true')
  })

  it('commits keyboard volume changes without a second mute command', async () => {
    const user = userEvent.setup()
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    act(() => screen.getByRole('slider', { name: 'Volume' }).focus())
    await user.keyboard('{ArrowRight}')
    expect(setVolume).toHaveBeenCalledExactlyOnceWith(1)
    expect(toggleMute).not.toHaveBeenCalled()
  })
})

describe('shuffle and repeat', () => {
  it('shows whether shuffle is on and switches it', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    const shuffle = screen.getByRole('button', { name: 'Shuffle' })
    expect(shuffle).toHaveAttribute('aria-pressed', 'false')
    expect(shuffle).toHaveAttribute('data-on', 'false')

    fireEvent.click(shuffle)

    expect(usePlayerStore.getState().shuffle).toBe(true)
    expect(shuffle).toHaveAttribute('aria-pressed', 'true')
    expect(shuffle).toHaveAttribute('data-on', 'true')
  })

  it('steps repeat from off to the queue to the song, and names each state', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    const repeat = screen.getByRole('button', { name: /^Repeat/ })
    const states = [0, 1, 2, 3].map(() => {
      const shown = [
        repeat.getAttribute('aria-label'),
        repeat.getAttribute('data-on'),
      ]
      fireEvent.click(repeat)
      return shown
    })

    expect(states).toEqual([
      ['Repeat: off', 'false'],
      ['Repeat: the queue', 'true'],
      ['Repeat: this song', 'true'],
      ['Repeat: off', 'false'],
    ])
  })

  it('follows a change made elsewhere', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    act(() => usePlayerStore.getState().applyPreferences({ repeat: 'one' }))

    expect(screen.getByRole('button', { name: 'Repeat: this song' })).toHaveAttribute('data-on', 'true')
  })
})

describe('party entry', () => {
  it('offers Invite people for the music playing, and no party chip outside a party', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    expect(screen.getByTestId('party-invite')).toHaveAttribute('data-kind', 'jam')
    expect(screen.queryByTestId('party-chip')).toBeNull()
    expect(screen.getByTestId('unanswered-device')).toBeInTheDocument()

    act(() => useVideoPresentation.getState().publish({ presented: { videoId: 'film', title: 'Fixture film', artwork: null } }))
    expect(screen.queryByTestId('unanswered-device')).toBeNull()
    act(() => useVideoPresentation.getState().publish({ presented: null }))
  })

  it('starts the jam from the current song at its position, with the songs queued after it', () => {
    const track = (publicId: string) => ({ publicId, title: publicId, available: true })
    usePlayerStore.setState({
      queue: [track('songEarlier0000000001'), track('song'), track('songNext000000000001'), track('songLater00000000001')],
      currentIndex: 1,
    })
    updateTime(42.5)
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    fireEvent.click(screen.getByTestId('party-invite'))

    expect(JSON.parse(screen.getByTestId('party-invite').textContent ?? '')).toEqual({
      current: { type: 'song', id: 'song' },
      position: 42.5,
      queue: [
        { type: 'song', id: 'songNext000000000001' },
        { type: 'song', id: 'songLater00000000001' },
      ],
    })
    updateTime(0)
  })
})

describe('now playing text', () => {
  it('renders the title, artist and album as separate items, each with its own language', () => {
    usePlayerStore.setState({
      currentTrack: {
        publicId: 'song',
        title: '直',
        artistName: '坂本龍一',
        albumName: '音楽図鑑',
        albumLanguage: 'jpn',
        available: true,
      },
    })

    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    const nowPlaying = screen.getByRole('group', { name: 'Now playing' })

    expect(within(nowPlaying).getByText('直')).toHaveAttribute('lang', 'ja')
    expect(within(nowPlaying).getByText('坂本龍一')).toHaveAttribute('lang', 'en')
    expect(within(nowPlaying).getByText('音楽図鑑')).toHaveAttribute('lang', 'ja')
  })
})

describe('the well', () => {
  afterEach(() => {
    useNotificationStore.getState().setPopoutOpen(false)
  })

  it('yields the well while the notification pane is open and holds it again once the pane closes', () => {
    render(<NowPlayingBar />, { wrapper: MemoryRouter })
    const nowPlaying = screen.getByRole('group', { name: 'Now playing' })
    expect(nowPlaying).toHaveAttribute('data-well', 'held')

    act(() => useNotificationStore.getState().setPopoutOpen(true))
    expect(nowPlaying).toHaveAttribute('data-well', 'yielded')

    act(() => useNotificationStore.getState().setPopoutOpen(false))
    expect(nowPlaying).toHaveAttribute('data-well', 'held')
  })

  it('gives the radio bar no well to yield while the pane is open', () => {
    useRadioStore.setState({ activeStation: station })
    act(() => useNotificationStore.getState().setPopoutOpen(true))

    const { container } = render(<NowPlayingBar />, { wrapper: MemoryRouter })

    expect(screen.getByTestId('radio-bar')).toBeInTheDocument()
    expect(screen.queryByTestId('unanswered-device')).toBeNull()
    expect(container.querySelector('[data-well]')).toBeNull()
  })
})

describe('the party player bar', () => {
  const controller = {
    playHere: vi.fn(() => true),
    backToParty: vi.fn(),
    resolvePendingStart: vi.fn(async () => {}),
  }
  let unregister: () => void

  beforeEach(() => {
    unregister = registerPartyPlaybackController(controller as unknown as PartyPlaybackController)
    usePartyStore.getState().follow(PARTY_ID)
    usePartyStore.getState().applyState(partyState({
      kind: 'jam',
      videoId: null,
      currentItem: {
        publicId: 'itemHarbour0000000001',
        mediaKind: 'song',
        mediaId: 'songHarbour0000000001',
        state: 'queued',
        duration: 240,
      },
      queue: [
        {
          publicId: 'itemHarbour0000000001',
          mediaKind: 'song',
          mediaId: 'songHarbour0000000001',
          state: 'queued',
          title: 'Harbour Lights',
          subtitle: 'Havnedrengene',
          addedBy: null,
          addedByName: null,
        },
      ],
    }))
  })

  afterEach(() => {
    unregister()
    usePartyPlaybackStore.getState().reset()
    usePartyStore.getState().reset()
  })

  it('carries the jam\'s chip in place of Invite people', () => {
    act(() => usePartyPlaybackStore.getState().setMode('following'))
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    expect(screen.getByTestId('party-chip')).toHaveAttribute('data-kind', 'jam')
    expect(screen.queryByTestId('party-invite')).toBeNull()
    expect(screen.queryByTestId('unanswered-device')).toBeNull()
  })

  it('says the party plays on another device, and plays it here on a tap', async () => {
    act(() => usePartyPlaybackStore.getState().setMode('elsewhere'))
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    expect(screen.getByRole('status')).toHaveTextContent('Playing on another device')
    expect(screen.queryByRole('button', { name: 'Pause' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Play' })).toBeNull()

    await userEvent.click(screen.getByRole('button', { name: 'Play here' }))

    expect(controller.playHere).toHaveBeenCalledOnce()
  })

  it('shows the jam\'s song in place of the personal track, and offers the way back after a step out', async () => {
    act(() => usePartyPlaybackStore.getState().setMode('stepped-out'))
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    const nowPlaying = screen.getByRole('group', { name: 'Now playing' })
    expect(within(nowPlaying).getByText('Harbour Lights')).toBeInTheDocument()
    expect(within(nowPlaying).getByText('Havnedrengene')).toBeInTheDocument()
    expect(within(nowPlaying).queryByText('Song')).toBeNull()
    expect(screen.getByRole('status')).toHaveTextContent('Stepped out of the party')

    await userEvent.click(screen.getByRole('button', { name: 'Back to the party' }))

    expect(controller.backToParty).toHaveBeenCalledOnce()
  })

  it('asks before personal playback starts during the party, and adds it to the party on request', async () => {
    act(() => {
      usePartyPlaybackStore.getState().setMode('following')
      usePartyPlaybackStore.getState().setPendingStart({
        intent: {
          action: 'load',
          media: {
            kind: 'song',
            publicId: 'songTideOne0000000001',
          },
        },
        addable: true,
      })
    })
    render(<NowPlayingBar />, { wrapper: MemoryRouter })

    const dialog = screen.getByRole('dialog', { name: 'Leave the party to play this?' })
    expect(within(dialog).getByRole('button', { name: 'Leave and play' })).toBeInTheDocument()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Add to party' }))

    expect(controller.resolvePendingStart).toHaveBeenCalledExactlyOnceWith('add')
  })
})
