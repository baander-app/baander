import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { registerPlaybackIntentHandler } from '@/features/session/services/playback-execution'
import { usePlayerStore } from '../../stores/player-store'
import { usePlayerVolume } from '../use-player-volume'

const handle = vi.fn(async () => {})
let unregister: () => void

beforeEach(() => {
  handle.mockClear()
  unregister = registerPlaybackIntentHandler(handle)
  usePlayerStore.setState({ ...usePlayerStore.getInitialState(), volume: 75 }, true)
})
afterEach(() => unregister())

const report = (volume: number) => act(() => usePlayerStore.getState().runtimeActions.applyPreferences({ volume, muted: false }))

describe('player volume control', () => {
  it('follows the thumb, sends one request on release and keeps its place until the report', () => {
    const { result } = renderHook(() => usePlayerVolume())
    for (const value of [70, 55, 40]) act(() => result.current.slider.onValueChange([value]))
    expect(result.current.slider.value).toEqual([40])
    expect(handle).not.toHaveBeenCalled()

    act(() => result.current.slider.onValueCommit([40]))
    expect(handle).toHaveBeenCalledExactlyOnceWith({ action: 'volume', volume: 0.4 })
    expect(result.current.slider.value).toEqual([40])

    report(40)
    expect(result.current.slider.value).toEqual([40])
    report(20)
    expect(result.current.slider.value).toEqual([20])
  })

  it('leaves the volume alone when the drag is cancelled', () => {
    const { result } = renderHook(() => usePlayerVolume())
    act(() => result.current.slider.onValueChange([10]))
    act(() => result.current.slider.onPointerCancel())
    expect(result.current.slider.value).toEqual([75])
    expect(handle).not.toHaveBeenCalled()
  })

  it('is silent when muted and at volume zero', () => {
    const { result } = renderHook(() => usePlayerVolume())
    expect(result.current.silent).toBe(false)
    act(() => usePlayerStore.getState().runtimeActions.applyPreferences({ muted: true }))
    expect(result.current).toMatchObject({ silent: true, volume: 0 })
    act(() => usePlayerStore.getState().runtimeActions.applyPreferences({ volume: 0, muted: false }))
    expect(result.current.silent).toBe(true)
  })
})
