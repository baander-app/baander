import type { Page, TestInfo } from '@playwright/test'
import { loadedRuntimeModule } from './loaded-runtime-module'

export type FrameSignal = 'requestVideoFrameCallback' | 'seeked'

/** A presented video frame, placed in the source by the signed start of its attachment. */
export interface PaintedFrame {
  at: number
  mediaTime: number
  origin: number
  sourceTime: number
  height: number | null
}

export interface SkipObservation {
  threshold: number
  inputAt: number | null
  originAtInput: number | null
  frame: PaintedFrame | null
}

export interface StartObservation {
  clickAt: number | null
  playingAt: number | null
}

export interface TimingMeasurement {
  browser: string
  delivery: string
  metric: 'firstPlayingAfterLoadMs' | 'skipToPictureMs'
  valueMs: number
  [detail: string]: unknown
}

interface PlaybackTimingProbe {
  frameSignal: FrameSignal
  signedStart: number | null
  origin: number
  clickArmed: boolean
  clickAt: number | null
  skip: SkipObservation | null
}

interface DiagnosticEvent {
  method?: string
  phase?: string
  performanceAt?: number
}

declare global {
  interface Window {
    playbackTiming?: PlaybackTimingProbe
  }
}

/**
 * Stamps inputs and presented frames on the page's `performance.now()` clock.
 *
 * A frame's source position is its media time plus the `startTime` of the signed answer its
 * attachment was loaded from. The player calls `load()` on the video element before it attaches
 * a new source, so the origin switches there: frames of the previous attachment never take the
 * new origin. Install before Play; `readStart` also needs `VideoDiagnostics.instrument` to run
 * before Play.
 */
export async function installPlaybackTiming(page: Page) {
  const clientModule = await loadedRuntimeModule(page, '/src/shared/api-client/axios-instance.ts')
  if (!clientModule) throw new Error('The application HTTP client has not loaded.')
  await page.evaluate(async (clientModule) => {
    if (window.playbackTiming) return

    interface SignedState {
      ready?: boolean
      startTime?: number | null
    }
    interface ClientResponse {
      config: { url?: string }
      data: unknown
    }
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ clientModule) as {
      AXIOS_INSTANCE: {
        interceptors: {
          response: {
            use(onFulfilled: (response: ClientResponse) => ClientResponse): number
          }
        }
      }
    }

    const probe: PlaybackTimingProbe = {
      frameSignal: 'requestVideoFrameCallback' in HTMLVideoElement.prototype
        ? 'requestVideoFrameCallback'
        : 'seeked',
      signedStart: null,
      origin: 0,
      clickArmed: false,
      clickAt: null,
      skip: null,
    }
    window.playbackTiming = probe

    // Response interceptors run before the player's continuation receives the answer.
    AXIOS_INSTANCE.interceptors.response.use((response) => {
      if (new URL(response.config.url ?? '', location.href).pathname !== '/api/stream/sign') {
        return response
      }
      const body = response.data as SignedState & { data?: SignedState }
      const state = body.data ?? body
      if (state.ready === true && typeof state.startTime === 'number') {
        probe.signedStart = state.startTime
      }
      return response
    })

    const present = (at: number, mediaTime: number, height: number | null) => {
      const skip = probe.skip
      if (!skip || skip.inputAt === null || skip.frame !== null || at < skip.inputAt) return
      const sourceTime = probe.origin + mediaTime
      if (sourceTime < skip.threshold) return
      skip.frame = {
        at,
        mediaTime,
        origin: probe.origin,
        sourceTime,
        height,
      }
    }

    const observed = new WeakSet<HTMLVideoElement>()
    const observe = (video: HTMLVideoElement) => {
      if (observed.has(video)) return
      observed.add(video)
      if (probe.frameSignal === 'requestVideoFrameCallback') {
        const frame: VideoFrameRequestCallback = (now, metadata) => {
          present(now, metadata.mediaTime, metadata.height)
          video.requestVideoFrameCallback(frame)
        }
        video.requestVideoFrameCallback(frame)
        return
      }
      // An attachment that starts at its first frame reaches the picture without a seek.
      const settled = () => {
        if (video.readyState < 2 || video.seeking) return
        present(performance.now(), video.currentTime, video.videoHeight || null)
      }
      video.addEventListener('seeked', settled)
      video.addEventListener('canplay', settled)
    }
    document.querySelectorAll('video').forEach(observe)

    const load = HTMLMediaElement.prototype.load
    HTMLMediaElement.prototype.load = function () {
      if (this instanceof HTMLVideoElement) {
        probe.origin = probe.signedStart ?? 0
        observe(this)
      }
      return load.call(this)
    }

    document.addEventListener('click', () => {
      if (!probe.clickArmed || probe.clickAt !== null) return
      probe.clickAt = performance.now()
    }, true)
    document.addEventListener('pointerup', () => {
      const skip = probe.skip
      if (!skip || skip.inputAt !== null) return
      skip.inputAt = performance.now()
      skip.originAtInput = probe.origin
    }, true)
  }, clientModule)
}

/** Stamps the next click, the Play press that starts the movie. */
export async function armStart(page: Page) {
  await page.evaluate(() => {
    const probe = window.playbackTiming
    if (!probe) throw new Error('Playback timing is not installed.')
    probe.clickArmed = true
    probe.clickAt = null
  })
}

/** The stamped Play click and the first `playing` event `VideoDiagnostics` recorded after it. */
export async function readStart(page: Page): Promise<StartObservation> {
  return page.evaluate(() => {
    const clickAt = window.playbackTiming?.clickAt ?? null
    if (clickAt === null) return { clickAt, playingAt: null }
    const diagnostics = (window as typeof window & {
      __playbackVideoDiagnostics?: DiagnosticEvent[]
    }).__playbackVideoDiagnostics ?? []
    const playing = diagnostics.find((event) =>
      event.method === 'native'
      && event.phase === 'playing'
      && typeof event.performanceAt === 'number'
      && event.performanceAt >= clickAt)
    return { clickAt, playingAt: playing?.performanceAt ?? null }
  })
}

/**
 * Stamps the next pointer release, the one that commits a timeline drag, and waits for the
 * first frame presented after it at or beyond `threshold` seconds of the source.
 */
export async function armSkip(page: Page, threshold: number) {
  await page.evaluate((threshold) => {
    const probe = window.playbackTiming
    if (!probe) throw new Error('Playback timing is not installed.')
    probe.skip = {
      threshold,
      inputAt: null,
      originAtInput: null,
      frame: null,
    }
  }, threshold)
}

export async function readSkip(page: Page): Promise<SkipObservation | null> {
  return page.evaluate(() => window.playbackTiming?.skip ?? null)
}

export async function frameSignal(page: Page): Promise<FrameSignal> {
  const signal = await page.evaluate(() => window.playbackTiming?.frameSignal)
  if (!signal) throw new Error('Playback timing is not installed.')
  return signal
}

/** Prints one `PLAYBACK_TIMING` line per measurement and keeps it as a test annotation. */
export function reportTiming(testInfo: TestInfo, measurement: TimingMeasurement) {
  const line = JSON.stringify(measurement)
  console.log(`PLAYBACK_TIMING ${line}`)
  testInfo.annotations.push({ type: 'playback-timing', description: line })
}
