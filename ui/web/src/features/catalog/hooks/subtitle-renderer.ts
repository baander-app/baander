import { createNativeSubtitleAppearance } from './native-subtitle-appearance'
import { registerStandaloneSubtitleTrack } from './native-subtitle-clock'
import { AXIOS_INSTANCE, apiOrigin } from '@/shared/api-client/axios-instance'
import type JASSUB from 'jassub'
import type { VideoPlaybackInformation } from './use-video-playback-information'

export class SubtitleRevisionError extends Error {
  constructor() {
    super('The selected subtitle source has changed.')
    this.name = 'SubtitleRevisionError'
  }
}

export type SubtitleTrack = VideoPlaybackInformation['subtitleTracks'][number]

interface SubtitleAssetBytes {
  bytes: ArrayBuffer
  revision: string
  sourceRevision: string
}

interface SubtitleAssetGrant {
  url: string
  revision: string
  sourceRevision: string
}

interface SubtitleFile {
  bytes: ArrayBuffer
  fontBytes: Uint8Array[]
}

function isStyled(track: SubtitleTrack): boolean {
  return ['ass', 'ssa'].includes(track.codec.toLowerCase())
}

export function subtitleTrackLabel(track: SubtitleTrack): string {
  return [
    track.title,
    track.language && track.language !== track.title ? track.language : '',
    track.isForced ? 'Forced' : '',
    track.isSdh ? 'SDH' : ''
  ].filter(Boolean).join(' · ') || 'Subtitles'
}

/** How often a file is asked for again after a failure that may pass. */
const MOST_FAILURES = 30
/** How often a file in preparation is asked for before the wait counts as slow. */
const SLOW_AFTER = 3
/** How often a file in preparation is asked for every second, before it is every five. */
const FREQUENT_WAITS = 30

/** Whether a worker is still reading the film for the file, rather than unable to give it. */
async function isBeingPrepared(response: Response): Promise<boolean> {
  const body = await response.json().catch(() => null) as { error?: { details?: { reason?: string } } } | null
  return body?.error?.details?.reason === 'subtitle_preparation_pending'
}

function pause(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise<void>((resolve, reject) => {
    const timer = window.setTimeout(done, ms)
    function done() {
      signal.removeEventListener('abort', cancelled)
      resolve()
    }
    function cancelled() {
      window.clearTimeout(timer)
      reject(signal.reason)
    }
    signal.addEventListener('abort', cancelled, { once: true })
  })
}

/**
 * Renders the video's subtitles. Each replacement cancels preparation before releasing the
 * previous renderer. With a party named, the asset grants admit the video as the party's item when
 * the caller's own libraries do not. onPreparing tells when the wait for a track gets long, and when
 * it is over.
 */
export function createSubtitleRenderer(
  video: HTMLVideoElement,
  onError: (error: unknown) => void,
  onNativeChoice?: (key: string) => void,
  party?: string,
  onPreparing?: (preparing: boolean) => void
) {
  let pending: AbortController | null = null
  let staging: AbortController | null = null
  let renderer: JASSUB | null = null
  let rendererReady = false
  let elements: HTMLTrackElement[] = []
  let blobUrl: string | null = null
  let origin = 0
  let offset = 0
  let selectedKey: string | null = null
  let pendingNativeChoice: string | null = null
  let loading = false
  let isPreparing = false
  const setPreparing = (preparing: boolean) => {
    if (isPreparing === preparing) return
    isPreparing = preparing
    onPreparing?.(preparing)
  }
  const cueBaselines = new Map<TextTrackCue, { start: number; end: number }>()
  const refreshNativeClock = () => {
    for (const element of elements) {
      for (const cue of Array.from(element.track.cues ?? [])) {
        let baseline = cueBaselines.get(cue)
        if (!baseline) {
          baseline = { start: cue.startTime, end: cue.endTime }
          cueBaselines.set(cue, baseline)
        }
        const start = baseline.start - origin + offset / 1000
        const end = baseline.end - origin + offset / 1000
        if (cue.startTime !== start) cue.startTime = start
        if (cue.endTime !== end) cue.endTime = end
      }
    }
  }
  const renderCurrentTime = () => {
    if (rendererReady && renderer && video.paused)
      renderer.setCurrentTime(true, video.currentTime + origin - offset / 1000, video.playbackRate)
  }
  video.addEventListener('seeked', renderCurrentTime)
  video.addEventListener('timeupdate', renderCurrentTime)
  const nativeChanged = () => {
    for (const track of Array.from(video.textTracks)) {
      if ((track.kind === 'subtitles' || track.kind === 'captions')
        && !elements.some((element) => element.track === track)
        && track.mode !== 'disabled')
        track.mode = 'disabled'
    }
    if (loading || !elements.length) return
    const showing = elements.filter((element) => element.track.mode === 'showing')
    const selected = showing.find((element) => element.dataset.subtitleKey === selectedKey)
    if (selected) {
      // Native restoration can re-enable a same-language placeholder without deselecting our current track.
      for (const element of showing) {
        if (element !== selected) element.track.mode = 'disabled'
      }
      pendingNativeChoice = null
      return
    }
    for (const extra of showing.slice(1)) extra.track.mode = 'disabled'
    const key = showing[0]?.dataset.subtitleKey ?? 'off'
    if (key !== (selectedKey ?? 'off') && key !== pendingNativeChoice) {
      pendingNativeChoice = key
      onNativeChoice?.(key)
    }
  }
  video.textTracks.addEventListener?.('change', nativeChanged)
  video.textTracks.addEventListener?.('addtrack', nativeChanged)
  const appearance = createNativeSubtitleAppearance(video)
  const detach = () => {
    loading = true
    pending?.abort()
    pending = null
    setPreparing(false)
    rendererReady = false
    renderer?.destroy()
    renderer = null
    for (const element of elements) {
      element.track.removeEventListener?.('cuechange', refreshNativeClock)
      // Chromium can retain native cue paint across a media-source replacement if a showing track is only detached.
      element.track.mode = 'disabled'
      element.remove()
    }
    elements = []
    cueBaselines.clear()
    if (blobUrl) URL.revokeObjectURL(blobUrl)
    blobUrl = null
  }
  const clear = () => {
    staging?.abort()
    staging = null
    detach()
  }
  const mountElements = (inventory: SubtitleTrack[]) => {
    elements = inventory.map((item) => {
      const element = document.createElement('track')
      element.kind = 'subtitles'
      element.label = subtitleTrackLabel(item)
      element.srclang = item.language || 'und'
      element.dataset.subtitleKey = item.key
      video.appendChild(element)
      element.track.mode = 'disabled'
      registerStandaloneSubtitleTrack(element.track)
      element.track.addEventListener?.('cuechange', refreshNativeClock)
      return element
    })
  }
  /**
   * A worker may have to read the whole film for its subtitles, which can take many minutes, so there
   * is no limit while the server says that it prepares the file. onSlow is called when that takes a few seconds.
   */
  const signedBytes = async (
    videoId: string,
    key: string,
    signal: AbortSignal,
    onSlow: () => void,
    expectedRevision?: string,
    expectedSourceRevision?: string
  ): Promise<SubtitleAssetBytes> => {
    let failures = 0
    let waits = 0
    while (failures < MOST_FAILURES) {
      signal.throwIfAborted()
      const signed = await AXIOS_INSTANCE.post<SubtitleAssetGrant>(
        `/api/videos/${encodeURIComponent(videoId)}/subtitle-assets/${encodeURIComponent(key)}/sign`,
        {},
        {
          signal,
          ...(party === undefined ? {} : { params: { party } })
        }
      )
      if (expectedRevision && signed.data.revision !== expectedRevision) throw new SubtitleRevisionError()
      if (expectedSourceRevision && signed.data.sourceRevision !== expectedSourceRevision) throw new SubtitleRevisionError()
      const url = new URL(signed.data.url, apiOrigin())
      if (url.origin !== apiOrigin()) throw new Error('Invalid subtitle asset origin.')
      const response = await fetch(url, {
        signal,
        credentials: 'omit',
        redirect: 'error'
      })
      if (response.status === 503) {
        if (await isBeingPrepared(response)) waits++
        else failures++
        if (waits === SLOW_AFTER) onSlow()
        await pause(waits > FREQUENT_WAITS ? 5000 : 1000, signal)
        continue
      }
      if ((expectedRevision || expectedSourceRevision) && [403, 404, 409, 410].includes(response.status)) throw new SubtitleRevisionError()
      if (!response.ok) throw new Error('Subtitle preparation failed. Select the track to retry.')
      return { bytes: await response.arrayBuffer(), revision: signed.data.revision, sourceRevision: signed.data.sourceRevision }
    }
    throw new Error('Subtitle preparation timed out. Select the track to retry.')
  }
  const loadFonts = async (
    videoId: string,
    keys: string[],
    sourceRevision: string,
    signal: AbortSignal,
    onSlow: () => void
  ): Promise<Uint8Array[]> => {
    if (!keys.length) return []
    if (!sourceRevision || keys.some((key) => !/^f[0-9]+$/.test(key))) throw new SubtitleRevisionError()
    return Promise.all(keys.map(async (key) => {
      const font = await signedBytes(videoId, key, signal, onSlow, undefined, sourceRevision)
      return new Uint8Array(font.bytes)
    }))
  }
  const showFile = async (track: SubtitleTrack, file: Promise<SubtitleFile>, signal: AbortSignal): Promise<void> => {
    try {
      const { bytes, fontBytes } = await file
      signal.throwIfAborted()
      if (isStyled(track)) {
        const [
          { default: Subtitles }, worker, wasm, modern, fallback
        ] = await Promise.all([
          import('jassub'),
          import('jassub/dist/jassub-worker.js?url'),
          import('jassub/dist/jassub-worker.wasm?url'),
          import('jassub/dist/jassub-worker-modern.wasm?url'),
          import('jassub/dist/default.woff2?url')
        ])
        signal.throwIfAborted()
        renderer = new Subtitles({
          video,
          subContent: new TextDecoder().decode(bytes),
          fonts: fontBytes,
          workerUrl: worker.default,
          wasmUrl: wasm.default,
          modernWasmUrl: modern.default,
          availableFonts: { 'liberation sans': fallback.default },
          useLocalFonts: false,
          offscreenRender: false,
          timeOffset: origin - offset / 1000
        })
        const instance = renderer
        await new Promise<void>((resolve, reject) => {
          const timer = window.setTimeout(
            () => finish(new Error('Subtitle renderer did not initialize.')),
            10000
          )
          const ready = () => finish()
          const failed = () => finish(new Error('Subtitle renderer failed.'))
          const cancelled = () => finish(signal.reason)
          function finish(error?: unknown) {
            window.clearTimeout(timer)
            instance.removeEventListener('ready', ready)
            instance.removeEventListener('error', failed)
            signal.removeEventListener('abort', cancelled)
            if (error) reject(error)
            else resolve()
          }
          instance.addEventListener('ready', ready, { once: true })
          instance.addEventListener('error', failed, { once: true })
          signal.addEventListener('abort', cancelled, { once: true })
        })
        signal.throwIfAborted()
        instance.addEventListener('error', () => {
          if (signal.aborted) return
          clear()
          onError(new Error('Subtitle renderer failed.'))
        }, { once: true })
        rendererReady = true
        instance.setCurrentTime(video.paused, video.currentTime + origin - offset / 1000, video.playbackRate)
        loading = false
        nativeChanged()
      } else {
        const element = elements.find((item) => item.dataset.subtitleKey === track.key)!
        blobUrl = URL.createObjectURL(new Blob([bytes], { type: 'text/vtt' }))
        element.src = blobUrl
        element.track.mode = 'showing'
        loading = false
        nativeChanged()
        element.addEventListener('load', () => {
          if (signal.aborted) return
          refreshNativeClock()
        }, { once: true })
        element.addEventListener('error', () => {
          if (signal.aborted) return
          clear()
          onError(new Error('Subtitle cues could not be loaded.'))
        }, { once: true })
      }
    } catch (error) {
      if (!signal.aborted) {
        clear()
        onError(error)
      }
    }
  }
  return {
    clear,
    /** Lets go of the present track with its stream. A choice whose file is still loading goes on, and is shown on the next stream. */
    detach,
    /** Whether a choice is still loading, which replaces the present track by itself. */
    isChoosing: () => staging !== null,
    dispose() {
      clear()
      appearance.dispose()
      video.removeEventListener('seeked', renderCurrentTime)
      video.removeEventListener('timeupdate', renderCurrentTime)
      video.textTracks.removeEventListener?.('change', nativeChanged)
      video.textTracks.removeEventListener?.('addtrack', nativeChanged)
    },
    setAppearance(size: 'small' | 'normal' | 'large', background: boolean) {
      appearance.set(size, background)
    },
    setClock(start: number, offsetMs: number) {
      origin = start
      offset = offsetMs
      if (renderer) Object.assign(renderer, { timeOffset: origin - offset / 1000 })
      renderCurrentTime()
      refreshNativeClock()
    },
    /**
     * Shows cues that came with an offline download, without asking the server for an asset.
     * The cues are a complete WebVTT document; null turns subtitles off.
     */
    selectLocal(track: SubtitleTrack | null, cues: string, inventory: SubtitleTrack[] = track ? [track] : []) {
      staging?.abort()
      staging = null
      pending?.abort()
      pending = null
      clear()
      selectedKey = track?.key ?? null
      pendingNativeChoice = null
      loading = !!track
      mountElements(inventory)
      if (!track) {
        nativeChanged()
        return
      }
      const selected = elements.find((element) => element.dataset.subtitleKey === track.key)
      if (!selected) {
        loading = false
        nativeChanged()
        return
      }
      selected.track.mode = 'showing'
      if (!track.isText) {
        loading = false
        nativeChanged()
        return
      }
      blobUrl = URL.createObjectURL(new Blob([cues], { type: 'text/vtt' }))
      selected.src = blobUrl
      loading = false
      nativeChanged()
      selected.addEventListener('load', () => {
        refreshNativeClock()
      }, { once: true })
      selected.addEventListener('error', () => {
        clear()
        onError(new Error('Subtitle cues could not be loaded.'))
      }, { once: true })
    },
    /**
     * Resolves once the track is shown, or once its preparation turns out to be slow: the track then
     * stays selected and appears when it is ready, and a failure goes to onError. With a revision
     * expected, the present track stays until then, and an earlier failure rejects.
     */
    async select(
      videoId: string,
      track: SubtitleTrack | null,
      fonts: { key: string }[] = [],
      inventory: SubtitleTrack[] = track ? [track] : [],
      renderCues = true,
      callerSignal?: AbortSignal,
      expectedRevision?: string
    ) {
      callerSignal?.throwIfAborted()
      staging?.abort()
      const preparing = new AbortController()
      staging = preparing
      const signal = preparing.signal
      // The caller can cancel the selection, but not a track that goes on loading after it.
      const cancel = () => {
        preparing.abort(callerSignal?.reason)
      }
      callerSignal?.addEventListener('abort', cancel, { once: true, signal })
      let reportSlow = () => {}
      const slow = new Promise<void>((resolve) => {
        reportSlow = resolve
      })
      const readFile = async (key: string, fontKeys: string[]): Promise<SubtitleFile> => {
        const asset = await signedBytes(videoId, key, signal, reportSlow, expectedRevision)
        const fontBytes = await loadFonts(videoId, fontKeys, asset.sourceRevision, signal, reportSlow)
        signal.throwIfAborted()
        return { bytes: asset.bytes, fontBytes }
      }
      const file = track?.isText && renderCues
        ? readFile(track.key, isStyled(track) ? track.fontKeys ?? fonts.map((font) => font.key) : [])
        : null
      if (expectedRevision && file) {
        try {
          await Promise.race([file, slow])
        } catch (error) {
          if (staging === preparing) staging = null
          preparing.abort()
          throw error
        }
      }
      if (staging !== preparing) throw new DOMException('Subtitle selection was replaced.', 'AbortError')
      staging = null
      clear()
      pending = preparing
      selectedKey = track?.key ?? null
      pendingNativeChoice = null
      loading = !!track
      mountElements(inventory)
      if (!track) {
        callerSignal?.removeEventListener('abort', cancel)
        nativeChanged()
        return
      }
      const selected = elements.find((element) => element.dataset.subtitleKey === track.key)
      if (selected) selected.track.mode = 'showing'
      if (!file) {
        callerSignal?.removeEventListener('abort', cancel)
        loading = false
        nativeChanged()
        return
      }
      let isShown = false
      const showing = showFile(track, file, signal).finally(() => {
        isShown = true
        if (!signal.aborted) setPreparing(false)
      })
      await Promise.race([showing, slow])
      callerSignal?.removeEventListener('abort', cancel)
      if (isShown || signal.aborted) return
      setPreparing(true)
      loading = false
      nativeChanged()
    }
  }
}
