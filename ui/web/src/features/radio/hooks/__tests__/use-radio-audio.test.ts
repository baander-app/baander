import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { registerPlaybackIntentHandler } from '@/features/session/services/playback-execution'
import { usePlayerStore } from '@/features/player/stores/player-store'
import type { RadioStation } from '@/features/radio/api/radio-api'
import { useRadioStore } from '../../stores/radio-store'
import { useRadioAudio } from '../use-radio-audio'

const station = { publicId: 'station', name: 'Station', streams: [] } as unknown as RadioStation
const handle = vi.fn(async () => {})
let unregister: () => void

beforeEach(() => {
  handle.mockClear()
  unregister = registerPlaybackIntentHandler(handle)
  usePlayerStore.setState({ ...usePlayerStore.getInitialState(), volume: 75 }, true)
})
afterEach(() => {
  unregister()
  useRadioStore.setState(useRadioStore.getInitialState(), true)
})

describe('radio volume', () => {
  it('follows the listener in this tab while a station is on, and asks the session again afterwards', () => {
    renderHook(() => useRadioAudio())
    const element = useRadioStore.getState().audioElement!
    act(() => useRadioStore.setState({ activeStation: station }))

    act(() => usePlayerStore.getState().setVolume(30))
    expect(element.volume).toBeCloseTo(0.3)
    act(() => usePlayerStore.getState().toggleMute())
    expect(element.volume).toBe(0)
    act(() => usePlayerStore.getState().toggleMute())
    expect(element.volume).toBeCloseTo(0.3)
    expect(handle).not.toHaveBeenCalled()

    act(() => useRadioStore.setState({ activeStation: null }))
    act(() => usePlayerStore.getState().setVolume(50))
    expect(handle).toHaveBeenCalledExactlyOnceWith({ action: 'volume', volume: 0.5 })
  })
})
