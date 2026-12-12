import type { Page } from '@playwright/test'
import { loadedRuntimeModule } from './loaded-runtime-module'

/** What the waiting screen showed after a DOM change, stamped on the page's `performance.now()` clock. */
export interface WaitingSample {
  at: number
  /** Whether the waiting screen's status region is in the player. */
  mounted: boolean
  spinner: boolean
  line: string
  /** `preview`: the timeline frame; `captured`: a frame captured before a change; `live`: the element's own frame under the scrim. */
  placeholder: 'none' | 'preview' | 'captured' | 'artwork' | 'live'
  covered: boolean
  slider: number | null
  readout: string | null
  /** How many distinct status regions have been mounted so far: a remount counts again. */
  statusNodes: number
  /** Whether the player shows its error alert. */
  alert: boolean
  alertText: string | null
  /** The Quality select's text, which shows a requested quality once the player has taken the change. */
  quality: string | null
}

/** One `/api/stream/sign` answer the player received, 503s included. */
export interface SignAnswer {
  sentAt: number
  at: number
  status: number
  stage: string | null
  /** Whether the answer has the stage field at all, null or not. */
  namesStage: boolean
  generation: number | null
  revision: number | null
  ready: boolean | null
  startTime: number | null
}

/** One answer of the seek control, with the generation the server accepted the seek into. */
export interface PositionAnswer {
  sentAt: number
  at: number
  acceptedGeneration: number | null
}

/** A presented frame, placed in the source by the signed start of its attachment. */
export interface PaintedFrame {
  at: number
  sourceTime: number
  origin: number
  height: number | null
  paused: boolean
}

export interface InputStamp {
  at: number
  kind: string
}

/** One draw of a video frame onto a canvas: the player's capture of the frame a change replaces. */
export interface FrameCapture {
  at: number
  durationMs: number
}

export interface WaitingLog {
  now: number
  samples: WaitingSample[]
  signs: SignAnswer[]
  positions: PositionAnswer[]
  frames: PaintedFrame[]
  inputs: InputStamp[]
  captures: FrameCapture[]
}

interface WaitingProbe {
  log: Omit<WaitingLog, 'now'>
  signedStart: number | null
  origin: number
}

declare global {
  interface Window {
    playbackWaitingProbe?: WaitingProbe
  }
}

const FRAME_LIMIT = 6000

/**
 * Records, on the page's clock, every change of the waiting screen, every signing and seek control
 * answer, every presented video frame and every key press, pointer release and click.
 *
 * The status region is the player's only `div[role="status"]`; the spinner is the `svg` inside it
 * and the placeholder is a sibling of it in the waiting screen. A frame's source position is its
 * media time plus the `startTime` of the signed answer its attachment was loaded from; the player
 * calls `load()` before it attaches a new source, so the origin switches there. Install once the
 * application has loaded and before the input under test.
 */
export async function installWaitingProbe(page: Page) {
  const clientModule = await loadedRuntimeModule(page, '/src/shared/api-client/axios-instance.ts')
  if (!clientModule) throw new Error('The application HTTP client has not loaded.')
  await page.evaluate(async ({ clientModule, frameLimit }) => {
    if (window.playbackWaitingProbe) return

    interface ClientConfig { url?: string }
    interface ClientResponse { config: ClientConfig; data: unknown; status: number }
    interface ClientError { config?: ClientConfig; response?: { status: number; data: unknown } }
    interface Interceptors<T> {
      use(onFulfilled: (value: T) => T, onRejected?: (error: unknown) => unknown): number
    }
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ clientModule) as {
      AXIOS_INSTANCE: {
        interceptors: {
          request: Interceptors<ClientConfig>
          response: Interceptors<ClientResponse>
        }
      }
    }

    const probe: WaitingProbe = {
      log: { samples: [], signs: [], positions: [], frames: [], inputs: [], captures: [] },
      signedStart: null,
      origin: 0,
    }
    window.playbackWaitingProbe = probe

    const sentAt = new WeakMap<object, number>()
    const pathOf = (config: ClientConfig | undefined) => new URL(config?.url ?? '', location.href).pathname
    const isSign = (config: ClientConfig | undefined) => pathOf(config) === '/api/stream/sign'
    const isPosition = (config: ClientConfig | undefined) =>
      /^\/api\/transcode\/sessions\/[^/]+\/position$/.test(pathOf(config))
    const record = (config: ClientConfig | undefined, status: number, data: unknown) => {
      const at = performance.now()
      const sent = config ? sentAt.get(config) ?? at : at
      if (isSign(config)) {
        interface Signed {
          generation?: number
          revision?: number
          ready?: boolean
          startTime?: number | null
          preparationStage?: string | null
          error?: { details?: { preparationStage?: string | null } }
        }
        const body = (data ?? {}) as Signed & { data?: Signed }
        const state = body.data ?? body
        const stage = status >= 400 ? body.error?.details?.preparationStage : state.preparationStage
        const namesStage = status >= 400
          ? 'preparationStage' in (body.error?.details ?? {})
          : 'preparationStage' in state
        probe.log.signs.push({
          sentAt: sent,
          at,
          status,
          stage: typeof stage === 'string' ? stage : null,
          namesStage,
          generation: status < 400 && typeof state.generation === 'number' ? state.generation : null,
          revision: status < 400 && typeof state.revision === 'number' ? state.revision : null,
          ready: status < 400 && typeof state.ready === 'boolean' ? state.ready : null,
          startTime: status < 400 && typeof state.startTime === 'number' ? state.startTime : null,
        })
        if (status < 400 && state.ready === true && typeof state.startTime === 'number') {
          probe.signedStart = state.startTime
        }
      } else if (isPosition(config) && status < 400) {
        const body = (data ?? {}) as { data?: { acceptedGeneration?: number } }
        const accepted = body.data?.acceptedGeneration
        probe.log.positions.push({ sentAt: sent, at, acceptedGeneration: typeof accepted === 'number' ? accepted : null })
      }
    }

    AXIOS_INSTANCE.interceptors.request.use((config) => {
      if (isSign(config) || isPosition(config)) sentAt.set(config, performance.now())
      return config
    })
    // Response interceptors run before the player's continuation receives the answer.
    AXIOS_INSTANCE.interceptors.response.use((response) => {
      record(response.config, response.status, response.data)
      return response
    }, (error: unknown) => {
      const failure = error as ClientError
      if (failure.response) record(failure.config, failure.response.status, failure.response.data)
      return Promise.reject(error)
    })

    const placeholderOf = (plane: Element | null): WaitingSample['placeholder'] => {
      if (!plane) return 'none'
      if (plane.querySelector(':scope > svg image')) return 'preview'
      const image = plane.querySelector(':scope > img')
      if (image instanceof HTMLImageElement) return image.src.startsWith('blob:') ? 'captured' : 'artwork'
      return 'live'
    }
    let last = ''
    const statusNodes = new WeakSet<Element>()
    let statusCount = 0
    const sample = () => {
      const dialog = document.querySelector('[role="dialog"]')
      const status = dialog?.querySelector('div[role="status"]') ?? null
      const plane = status?.parentElement ?? null
      const slider = Array.from(dialog?.querySelectorAll('[role="slider"]') ?? [])
        .find(element => element.getAttribute('aria-label') === 'Seek video')
      const readout = Array.from(dialog?.querySelectorAll('span') ?? [])
        .find(element => element.textContent?.includes(' remaining'))
      const value = slider?.getAttribute('aria-valuenow')
      if (status && !statusNodes.has(status)) {
        statusNodes.add(status)
        statusCount++
      }
      const current: Omit<WaitingSample, 'at'> = {
        mounted: status !== null,
        spinner: status?.querySelector('svg') != null,
        line: status?.querySelector('span')?.textContent ?? '',
        placeholder: placeholderOf(plane),
        covered: plane ? getComputedStyle(plane).backgroundColor === 'rgb(0, 0, 0)' : false,
        slider: value == null ? null : Number(value),
        readout: readout?.textContent ?? null,
        statusNodes: statusCount,
        alert: dialog?.querySelector('[role="alert"]') != null,
        alertText: dialog?.querySelector('[role="alert"]')?.textContent ?? null,
        quality: dialog?.querySelector('[role="combobox"][aria-label="Quality"]')?.textContent ?? null,
      }
      const key = JSON.stringify(current)
      if (key === last) return
      last = key
      probe.log.samples.push({ at: performance.now(), ...current })
    }
    new MutationObserver(sample).observe(document.body, {
      subtree: true,
      childList: true,
      characterData: true,
      attributes: true,
      attributeFilter: ['aria-valuenow', 'src', 'role'],
    })
    sample()

    const present = (video: HTMLVideoElement, at: number, mediaTime: number, height: number | null) => {
      const frames = probe.log.frames
      frames.push({ at, sourceTime: probe.origin + mediaTime, origin: probe.origin, height, paused: video.paused })
      if (frames.length > frameLimit) frames.shift()
    }
    const frameCallbacks = 'requestVideoFrameCallback' in HTMLVideoElement.prototype
    const observed = new WeakSet<HTMLVideoElement>()
    const observe = (video: HTMLVideoElement) => {
      if (observed.has(video)) return
      observed.add(video)
      if (frameCallbacks) {
        const frame: VideoFrameRequestCallback = (now, metadata) => {
          present(video, now, metadata.mediaTime, metadata.height)
          video.requestVideoFrameCallback(frame)
        }
        video.requestVideoFrameCallback(frame)
        return
      }
      const settled = () => {
        if (video.readyState < 2 || video.seeking) return
        present(video, performance.now(), video.currentTime, video.videoHeight || null)
      }
      video.addEventListener('seeked', settled)
      video.addEventListener('canplay', settled)
      video.addEventListener('timeupdate', settled)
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

    const drawImage = CanvasRenderingContext2D.prototype.drawImage
    CanvasRenderingContext2D.prototype.drawImage = function (this: CanvasRenderingContext2D, ...args: unknown[]) {
      const start = performance.now()
      try {
        return (drawImage as (...parameters: unknown[]) => void).apply(this, args)
      } finally {
        if (args[0] instanceof HTMLVideoElement) {
          probe.log.captures.push({ at: start, durationMs: performance.now() - start })
        }
      }
    } as typeof drawImage

    const stamp = (kind: string) => probe.log.inputs.push({ at: performance.now(), kind })
    document.addEventListener('keydown', event => stamp(`keydown:${event.key}`), true)
    document.addEventListener('pointerup', () => stamp('pointerup'), true)
    document.addEventListener('click', () => stamp('click'), true)
  }, { clientModule, frameLimit: FRAME_LIMIT })
}

export async function readWaitingLog(page: Page): Promise<WaitingLog> {
  return page.evaluate(() => {
    const probe = window.playbackWaitingProbe
    if (!probe) throw new Error('The waiting probe is not installed.')
    return { now: performance.now(), ...structuredClone(probe.log) }
  })
}

/** The source position of the video element now, by the origin of its attachment. */
export async function sourcePosition(page: Page): Promise<{ position: number; paused: boolean; readyState: number; height: number }> {
  return page.locator('video').evaluate((video) => {
    if (!(video instanceof HTMLVideoElement)) throw new Error('The player has no video element.')
    const origin = window.playbackWaitingProbe?.origin ?? 0
    return { position: origin + video.currentTime, paused: video.paused, readyState: video.readyState, height: video.videoHeight }
  })
}

/** `formatVideoTime`'s format: m:ss below an hour, h:mm:ss from an hour on. */
export function clock(seconds: number): string {
  const whole = Math.max(0, Math.floor(seconds))
  const hours = Math.floor(whole / 3600)
  const minutes = Math.floor((whole % 3600) / 60)
  const rest = String(whole % 60).padStart(2, '0')
  return hours ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`
}

/**
 * The stage line the viewer should read for a skip or a start, by the preparation stage of the
 * answer that counts. A skip and a start without a stage name their cause.
 */
export function expectedLine(cause: 'skip' | 'start', stage: string | null, target: number | null): string {
  const at = target === null || target === 0 ? null : clock(target)
  const starting = at === null ? 'Starting the video…' : `Starting the video at ${at}…`
  const producing = at === null ? 'Preparing the video…' : `Preparing the video from ${at}…`
  switch (stage) {
    case 'awaiting_video_slot':
      return 'Waiting for a free video slot…'
    case 'preparing_subtitles':
      return 'Preparing subtitles…'
    case 'starting':
      return starting
    case 'producing':
      return producing
    default:
      return cause === 'start' ? starting : producing
  }
}

/**
 * One wait in the sample log: from the first sample after `after` with the status region mounted
 * to the first later sample without it, or null while it has not begun.
 */
export function waitAfter(samples: WaitingSample[], after: number) {
  const begin = samples.findIndex(sample => sample.at >= after && sample.mounted)
  if (begin < 0) return null
  const endIndex = samples.findIndex((sample, index) => index > begin && !sample.mounted)
  const during = samples.slice(begin, endIndex < 0 ? undefined : endIndex)
  return {
    mountedAt: samples[begin]!.at,
    endedAt: endIndex < 0 ? null : samples[endIndex]!.at,
    samples: during,
    spinnerAt: during.find(sample => sample.spinner)?.at ?? null,
  }
}

export interface LineCheck {
  at: number
  shown: string
  expected: string
  stage: string | null
}

const LINE_SETTLE_MS = 300

/**
 * Compares the line on screen with the line the counting answer names: at each change of the
 * line, and 300 ms after each answer that no later answer followed within that time. Only moments
 * between the stage line's threshold and the long-wait threshold count.
 *
 * For a skip, an answer counts once the server has accepted the latest seek: it arrived after the
 * seek control's answer and names that generation or a later one, and of those the one with the
 * highest generation and revision is current. Before the acceptance no answer counts. For a start,
 * every answer after the Play counts, busy answers included, and the latest is current.
 */
export function stageLineChecks(
  log: WaitingLog,
  wait: { cause: 'skip' | 'start'; target: number | null; startedAt: number; inputAt: number; endedAt: number },
): LineCheck[] {
  const begin = wait.startedAt + 3000 + 100
  const end = Math.min(wait.startedAt + 30_000 - 100, wait.endedAt - 50)
  const counting = (at: number): SignAnswer | null => {
    if (wait.cause === 'start') {
      return log.signs.filter(answer => answer.at >= wait.inputAt && answer.at <= at).at(-1) ?? null
    }
    const acceptance = log.positions
      .filter(answer => answer.at >= wait.inputAt && answer.at <= at && answer.acceptedGeneration !== null)
      .at(-1)
    if (!acceptance) return null
    const candidates = log.signs.filter(answer => answer.status < 400 && answer.at >= acceptance.at && answer.at <= at
      && (answer.generation ?? -1) >= acceptance.acceptedGeneration!)
    return candidates.reduce<SignAnswer | null>((current, answer) => {
      if (!current) return answer
      const order = (answer.generation! - current.generation!) || (answer.revision! - current.revision!)
      return order >= 0 ? answer : current
    }, null)
  }
  const shownAt = (at: number) => log.samples.filter(sample => sample.at <= at).at(-1)?.line ?? ''
  const moments = [
    ...log.samples
      .filter((sample, index) => index > 0 && sample.line !== log.samples[index - 1]!.line)
      .map(sample => sample.at),
    ...log.signs
      .filter((answer, index) => {
        const next = log.signs[index + 1]
        return !next || next.at > answer.at + LINE_SETTLE_MS
      })
      .map(answer => answer.at + LINE_SETTLE_MS),
  ].filter(at => at >= begin && at <= end).sort((left, right) => left - right)
  return moments.map(at => {
    const stage = counting(at)?.stage ?? null
    return { at, shown: shownAt(at), expected: expectedLine(wait.cause, stage, wait.target), stage }
  })
}
