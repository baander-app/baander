import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { usePartyPlaybackStore } from '@/features/party/stores/party-playback-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { spokenControls } from '../../services/spoken-controls'
import { usePlayerStore } from '../../stores/player-store'
import { useSpokenStore } from '../../stores/spoken-store'
import { usePlayingItem } from '../use-playing-item'

const stop = vi.hoisted(() => vi.fn(() => Promise.resolve()))
vi.mock('@/features/radio/hooks/use-radio-playback', () => ({ useRadioPlayback: () => ({ stop }) }))

const setIsPlaying = vi.fn()

beforeEach(() => {
  usePlayerStore.setState({
    currentTrack: { publicId: 'song', title: 'Low Tide', available: true },
    isPlaying: true,
    setIsPlaying,
  })
})

afterEach(() => {
  usePlayerStore.setState(usePlayerStore.getInitialState(), true)
  useSpokenStore.setState(useSpokenStore.getInitialState(), true)
  useRadioStore.setState(useRadioStore.getInitialState(), true)
  usePartyPlaybackStore.setState(usePartyPlaybackStore.getInitialState(), true)
  vi.restoreAllMocks()
  vi.clearAllMocks()
})

it('is nothing without a song', () => {
  usePlayerStore.setState({ currentTrack: null })
  expect(renderHook(usePlayingItem).result.current).toBeNull()
})

it('is the song, then the book over it, then the station over both', () => {
  const setSpokenPlaying = vi.spyOn(spokenControls, 'setPlaying').mockResolvedValue()
  const { result } = renderHook(usePlayingItem)
  expect(result.current).toMatchObject({ title: 'Low Tide', action: 'pause' })
  result.current!.press()
  expect(setIsPlaying).toHaveBeenCalledExactlyOnceWith(false)

  act(() => useSpokenStore.setState({
    item: { publicId: 'book', title: 'The Harbour Keeper' } as SpokenItemResource,
    isPlaying: false,
  }))
  expect(result.current).toMatchObject({ title: 'The Harbour Keeper', action: 'play' })
  result.current!.press()
  expect(setSpokenPlaying).toHaveBeenCalledExactlyOnceWith(true)

  act(() => useRadioStore.setState({ activeStation: { publicId: 'station', name: 'Coast Radio' } as never }))
  expect(result.current).toMatchObject({ title: 'Coast Radio', action: 'stop' })
  result.current!.press()
  expect(stop).toHaveBeenCalledOnce()
})

it('leaves a party to its own bar', () => {
  usePartyPlaybackStore.setState({ mode: 'follower' as never })
  expect(renderHook(usePlayingItem).result.current).toBeNull()
})
