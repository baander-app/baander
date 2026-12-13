import type { Page } from '@playwright/test'
import { expectProductionBundle } from '../production-bundle'

/** What the waiting screen showed after a DOM change, stamped on the page's `performance.now()` clock. */
export interface WaitingSample {
  at: number
  /** Whether the waiting screen's status region is in the player. */
  mounted: boolean
  spinner: boolean
  line: string
  /**
   * `preview`: the timeline frame; `artwork`: a start's backdrop or still; `captured`: a frame
   * captured before a change; `live`: no picture of its own, so the element's frame under the
   * scrim, or black while a start covers the player.
   */
  placeholder: 'none' | 'preview' | 'captured' | 'artwork' | 'live'
  /** The `src` of the placeholder image, when the placeholder is one. */
  pictureSource: string | null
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
  /** The public ID of the transcode session the answer signs. */
  sessionId: string | null
}

/** One answer this tab sent for a playback session command, stamped when it was sent. */
export interface SessionAck {
  at: number
  commandId: string | null
  outcome: string | null
  position: number | null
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
  acks: SessionAck[]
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
 * answer, every playback command answer the tab sends, every presented video frame and every key
 * press, pointer release and click.
 *
 * The answers are read from `XMLHttpRequest`, which the app's HTTP client sends through in the
 * browser, so the probe works the same with the dev server's modules and a production bundle.
 * The status region is the player's only `div[role="status"]`; the spinner is the `svg` inside it
 * and the placeholder is a sibling of it in the waiting screen. A frame's source position is its
 * media time plus the `startTime` of the signed answer its attachment was loaded from; the player
 * calls `load()` before it attaches a new source, so the origin switches there. Install once the
 * application has loaded and before the input under test.
 */
export async function installWaitingProbe(page: Page) {
  await expectProductionBundle(page)
  await page.evaluate(({ frameLimit }) => {
    if (window.playbackWaitingProbe) return

    const probe: WaitingProbe = {
      log: { samples: [], signs: [], positions: [], acks: [], frames: [], inputs: [], captures: [] },
      signedStart: null,
      origin: 0,
    }
    window.playbackWaitingProbe = probe

    interface Exchange { path: string; sentAt: number | null }
    const exchanges = new WeakMap<XMLHttpRequest, Exchange>()
    const isSign = (path: string) => path === '/api/stream/sign'
    const isPosition = (path: string) => /^\/api\/transcode\/sessions\/[^/]+\/position$/.test(path)
    const isAck = (path: string) => path === '/api/session/ack'
    const recordAck = (body: unknown) => {
      interface Ack { commandId?: unknown; outcome?: unknown; position?: unknown }
      let ack: Ack = {}
      try {
        ack = (typeof body === 'string' ? JSON.parse(body) : {}) as Ack
      } catch {
        // An unreadable body still marks that an answer was sent.
      }
      probe.log.acks.push({
        at: performance.now(),
        commandId: typeof ack.commandId === 'string' ? ack.commandId : null,
        outcome: typeof ack.outcome === 'string' ? ack.outcome : null,
        position: typeof ack.position === 'number' ? ack.position : null,
      })
    }
    const record = (exchange: Exchange, status: number, data: unknown) => {
      const at = performance.now()
      const sent = exchange.sentAt ?? at
      if (isSign(exchange.path)) {
        interface Signed {
          generation?: number
          revision?: number
          ready?: boolean
          startTime?: number | null
          sessionId?: string | null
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
          sessionId: status < 400 && typeof state.sessionId === 'string' ? state.sessionId : null,
        })
        if (status < 400 && state.ready === true && typeof state.startTime === 'number') {
          probe.signedStart = state.startTime
        }
      } else if (isPosition(exchange.path) && status < 400) {
        const body = (data ?? {}) as { data?: { acceptedGeneration?: number } }
        const accepted = body.data?.acceptedGeneration
        probe.log.positions.push({ sentAt: sent, at, acceptedGeneration: typeof accepted === 'number' ? accepted : null })
      }
    }
    const answerOf = (request: XMLHttpRequest): unknown => {
      try {
        if (request.responseType === 'json') return request.response
        if (request.responseType === '' || request.responseType === 'text') return JSON.parse(request.responseText)
      } catch {
        // A body that is not JSON records as an empty answer.
      }
      return null
    }
    // Status 0 is a request that got no answer: aborted, failed or cancelled.
    function answered(this: XMLHttpRequest) {
      const exchange = exchanges.get(this)
      if (!exchange || this.status === 0 || !(isSign(exchange.path) || isPosition(exchange.path))) return
      record(exchange, this.status, answerOf(this))
    }

    const open = XMLHttpRequest.prototype.open
    XMLHttpRequest.prototype.open = function (this: XMLHttpRequest, ...args: unknown[]) {
      const first = !exchanges.has(this)
      exchanges.set(this, { path: new URL(String(args[1]), location.href).pathname, sentAt: null })
      ;(open as (...parameters: unknown[]) => void).apply(this, args)
      // The browser runs a microtask checkpoint after each listener of an event it dispatches, so
      // a listener added after axios sets its onloadend, between open() and send(), would run
      // after the player's continuation has the answer. Added here, ahead of axios's handler, it
      // records each answer before the player receives it.
      if (first) this.addEventListener('loadend', answered)
    } as typeof open
    const send = XMLHttpRequest.prototype.send
    XMLHttpRequest.prototype.send = function (this: XMLHttpRequest, body?: Document | XMLHttpRequestBodyInit | null) {
      const exchange = exchanges.get(this)
      if (exchange) {
        exchange.sentAt = performance.now()
        if (isAck(exchange.path)) recordAck(body)
      }
      send.call(this, body)
    }

    // A start covers the player, so its image is the title's artwork, also when a first-party
    // image arrives as a blob; an uncovered blob is the frame a change captured.
    const placeholderOf = (plane: Element | null, covered: boolean): WaitingSample['placeholder'] => {
      if (!plane) return 'none'
      if (plane.querySelector(':scope > svg image')) return 'preview'
      const image = plane.querySelector(':scope > img')
      if (image instanceof HTMLImageElement) return covered || !image.src.startsWith('blob:') ? 'artwork' : 'captured'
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
      const covered = plane ? getComputedStyle(plane).backgroundColor === 'rgb(0, 0, 0)' : false
      const picture = plane?.querySelector(':scope > img')
      const current: Omit<WaitingSample, 'at'> = {
        mounted: status !== null,
        spinner: status?.querySelector('svg') != null,
        line: status?.querySelector('span')?.textContent ?? '',
        placeholder: placeholderOf(plane, covered),
        pictureSource: picture instanceof HTMLImageElement ? picture.src : null,
        covered,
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
  }, { frameLimit: FRAME_LIMIT })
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

/** The media requests a transcode delivery makes: its manifests, playlists, init and media segments and subtitles. */
const TRANSCODE_MEDIA = /^\/api\/transcode\/.+\.(?:m3u8|mpd|mp4|m4s|vtt)$/

/** A media request the hold held back or answered itself, by its path. */
export interface HeldRequest {
  path: string
  outcome: 'held' | 'failed'
}

/**
 * Stands between the player and the transcode media, so a wait lasts as long as a check needs
 * without changing the server: the signing answers, the seek control and the session commands
 * still go through, only the media does not arrive.
 */
export interface MediaHold {
  /** Holds every media request from now on until `release` or `fail`. */
  hold(): void
  /** Lets the held requests and every later one through. */
  release(): void
  /** Answers the held requests and every later one with `status` until `release`, as a server that lost the media. */
  fail(status: number): void
  readonly requests: HeldRequest[]
}

export async function installMediaHold(page: Page): Promise<MediaHold> {
  let mode: 'pass' | 'hold' | 'fail' = 'pass'
  let failure = 404
  let held: (() => void)[] = []
  const requests: HeldRequest[] = []
  const wake = () => {
    const waiting = held
    held = []
    waiting.forEach(resume => resume())
  }
  await page.route(url => TRANSCODE_MEDIA.test(url.pathname), async (route) => {
    const path = new URL(route.request().url()).pathname
    if (mode === 'hold') {
      requests.push({ path, outcome: 'held' })
      await new Promise<void>(resume => held.push(resume))
    }
    // The player may have given up on a held request, which then takes no answer.
    if (mode === 'fail') {
      requests.push({ path, outcome: 'failed' })
      await route.fulfill({ status: failure, body: '' }).catch(() => undefined)
    } else {
      await route.continue().catch(() => undefined)
    }
  })
  return {
    requests,
    hold: () => {
      mode = 'hold'
    },
    release: () => {
      mode = 'pass'
      wake()
    },
    fail: (status) => {
      mode = 'fail'
      failure = status
      wake()
    },
  }
}
