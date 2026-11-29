import { afterEach, describe, expect, it, vi } from 'vitest'
import { createNativeSubtitleAppearance } from '../native-subtitle-appearance'

afterEach(() => vi.restoreAllMocks())

function fixture() {
  const video = document.createElement('video')
  let bounds = { width: 1280, height: 900 }
  Object.defineProperty(video, 'videoWidth', { configurable: true, value: 1920 })
  Object.defineProperty(video, 'videoHeight', { configurable: true, value: 1080 })
  vi.spyOn(video, 'getBoundingClientRect').mockImplementation(() => bounds as DOMRect)
  const appearance = createNativeSubtitleAppearance(video)
  const rule = () => document.head.querySelector('style:last-of-type')!.textContent
  return { video, appearance, rule, resize: (width: number, height: number) => { bounds = { width, height } } }
}

describe('native subtitle appearance', () => {
  it('initializes Normal and keeps explicit Normal and Large on one video-relative scale', () => {
    const { appearance, rule } = fixture()
    const initial = rule()
    expect(initial).toContain('font-size: 36px')
    appearance.set('large', true)
    expect(rule()).toContain('font-size: 45px')
    appearance.set('normal', true)
    expect(rule()).toBe(initial)
    appearance.set('small', false)
    expect(rule()).toContain('font-size: 28.8px')
    expect(rule()).toContain('background-color: transparent')
    appearance.dispose()
  })

  it('uses the letterboxed content height and retains the choice across resize and fullscreen', () => {
    const { video, appearance, rule, resize } = fixture()
    appearance.set('large', false)
    resize(640, 900)
    video.dispatchEvent(new Event('resize'))
    expect(rule()).toContain('font-size: 22.5px')
    resize(1920, 1080)
    document.dispatchEvent(new Event('fullscreenchange'))
    expect(rule()).toContain('font-size: 67.5px')
    expect(rule()).toContain('background-color: transparent')
    appearance.dispose()
    expect(video.dataset.subtitleStyle).toBeUndefined()
  })
  it('disconnects geometry observation and removes its style on disposal', () => {
    const observe = vi.spyOn(ResizeObserver.prototype, 'observe')
    const disconnect = vi.spyOn(ResizeObserver.prototype, 'disconnect')
    const { video, appearance } = fixture()
    expect(observe).toHaveBeenCalledExactlyOnceWith(video)
    appearance.dispose()
    appearance.dispose()
    expect(disconnect).toHaveBeenCalledOnce()
    expect(video.dataset.subtitleStyle).toBeUndefined()
  })

})
