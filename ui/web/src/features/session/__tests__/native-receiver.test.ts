import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { registerNativeReceiver, resetNativeReceiverForTests, showNativeReceiver, supportsNativeAirPlay } from '../services/native-receiver'
import { useNativeReceiverStore } from '../stores/native-receiver-store'

interface AirPlayElement extends HTMLMediaElement {
  webkitShowPlaybackTargetPicker?: () => void
  webkitCurrentPlaybackTargetIsWireless?: boolean
}

let picker: ReturnType<typeof vi.fn>

beforeEach(() => {
  picker = vi.fn()
  Object.defineProperty(HTMLMediaElement.prototype, 'webkitShowPlaybackTargetPicker', { configurable: true, writable: true, value: picker })
})

afterEach(() => {
  resetNativeReceiverForTests()
  Reflect.deleteProperty(HTMLMediaElement.prototype, 'webkitShowPlaybackTargetPicker')
})

describe('native AirPlay receiver route', () => {
  it('registers a media element, opens the system picker and reflects the wireless route', () => {
    expect(supportsNativeAirPlay()).toBe(true)
    const audio = document.createElement('audio')
    audio.setAttribute('src', '/api/stream/track?id=abc')
    const unregister = registerNativeReceiver('song', audio)

    expect(audio.getAttribute('x-webkit-airplay')).toBe('allow')
    expect(useNativeReceiverStore.getState()).toMatchObject({ supported: true, available: true, wireless: false, targetKind: 'song' })
    expect(showNativeReceiver()).toBe(true)
    expect(picker).toHaveBeenCalledTimes(1)

    ;(audio as AirPlayElement).webkitCurrentPlaybackTargetIsWireless = true
    audio.dispatchEvent(new Event('webkitcurrentplaybacktargetiswirelesschanged'))
    expect(useNativeReceiverStore.getState()).toMatchObject({ wireless: true, targetKind: 'song' })

    unregister()
    expect(useNativeReceiverStore.getState()).toMatchObject({ wireless: false, targetKind: null })
  })

  it('marks video inline for AirPlay and tracks paused route state', () => {
    const video = document.createElement('video')
    Object.defineProperty(video, 'paused', { configurable: true, value: true })
    const unregister = registerNativeReceiver('video', video)
    expect(video.getAttribute('x-webkit-airplay')).toBe('allow')
    expect(video.getAttribute('playsinline')).toBe('')
    ;(video as AirPlayElement).webkitCurrentPlaybackTargetIsWireless = true
    video.dispatchEvent(new Event('webkitcurrentplaybacktargetiswirelesschanged'))
    expect(useNativeReceiverStore.getState()).toMatchObject({ wireless: true, paused: true, targetKind: 'video' })
    unregister()
    expect(useNativeReceiverStore.getState()).toMatchObject({ wireless: false, paused: false, targetKind: null })
  })

  it('tracks availability events and refuses a picker without a loaded element', () => {
    const video = document.createElement('video')
    const unregister = registerNativeReceiver('video', video)
    expect(showNativeReceiver()).toBe(false)

    video.setAttribute('src', '/api/stream/video?id=abc')
    const unavailable = new Event('webkitplaybacktargetavailabilitychanged') as Event & { availability: string }
    unavailable.availability = 'not-available'
    video.dispatchEvent(unavailable)
    expect(useNativeReceiverStore.getState().available).toBe(false)

    const available = new Event('webkitplaybacktargetavailabilitychanged') as Event & { availability: string }
    available.availability = 'available'
    video.dispatchEvent(available)
    expect(useNativeReceiverStore.getState().available).toBe(true)
    expect(showNativeReceiver()).toBe(true)
    unregister()
  })

  it('does not offer the route when the browser has no system picker', () => {
    Reflect.deleteProperty(HTMLMediaElement.prototype, 'webkitShowPlaybackTargetPicker')
    expect(supportsNativeAirPlay()).toBe(false)
    const audio = document.createElement('audio')
    const unregister = registerNativeReceiver('song', audio)
    expect(audio.hasAttribute('x-webkit-airplay')).toBe(false)
    expect(showNativeReceiver()).toBe(false)
    expect(useNativeReceiverStore.getState()).toMatchObject({ supported: false, targetKind: null })
    unregister()
  })
})
