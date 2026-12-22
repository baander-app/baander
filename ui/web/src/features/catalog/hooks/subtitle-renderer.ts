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

export function subtitleTrackLabel(track: SubtitleTrack): string {
  return [
    track.title,
    track.language && track.language !== track.title ? track.language : '',
    track.isForced ? 'Forced' : '',
    track.isSdh ? 'SDH' : ''
  ].filter(Boolean).join(' · ') || 'Subtitles'
}

/**
 * Renders the video's subtitles. Each replacement cancels preparation before releasing the
 * previous renderer. With a party named, the asset grants admit the video as the party's item when
 * the caller's own libraries do not.
 */
export function createSubtitleRenderer(
  video: HTMLVideoElement,
  onError: (error: unknown) => void,
  onNativeChoice?: (key: string) => void,
  party?: string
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
  const clear = () => {
    loading = true
    staging?.abort()
    staging = null
    pending?.abort()
    pending = null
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
  const signedBytes = async (
    videoId: string,
    key: string,
    signal: AbortSignal,
    expectedRevision?: string,
    expectedSourceRevision?: string
  ): Promise<SubtitleAssetBytes> => {
    for (let attempt = 0; attempt < 30; attempt++) {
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
        await new Promise<void>((resolve, reject) => {
          const timer = window.setTimeout(done, 1000)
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
    signal: AbortSignal
  ): Promise<Uint8Array[]> => {
    if (!keys.length) return []
    if (!sourceRevision || keys.some((key) => !/^f[0-9]+$/.test(key))) throw new SubtitleRevisionError()
    return Promise.all(keys.map(async (key) => {
      const font = await signedBytes(videoId, key, signal, undefined, sourceRevision)
      return new Uint8Array(font.bytes)
    }))
  }
  return {
    clear,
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
    async select(
      videoId: string,
      track: SubtitleTrack | null,
      fonts: { key: string }[] = [],
      inventory: SubtitleTrack[] = track ? [track] : [],
      renderCues = true,
      callerSignal?: AbortSignal,
      expectedRevision?: string
    ) {
      staging?.abort()
      const preparing = new AbortController()
      staging = preparing
      const signal = callerSignal ? AbortSignal.any([preparing.signal, callerSignal]) : preparing.signal
      let stagedAsset: SubtitleAssetBytes | undefined
      let stagedFonts: Uint8Array[] | undefined
      if (expectedRevision && track && renderCues && track.isText) {
        try {
          const fontKeys = ['ass', 'ssa'].includes(track.codec.toLowerCase()) ? track.fontKeys : []
          const asset = await signedBytes(videoId, track.key, signal, expectedRevision)
          const fontBytes = await loadFonts(videoId, fontKeys, asset.sourceRevision, signal)
          signal.throwIfAborted()
          stagedAsset = asset
          stagedFonts = fontBytes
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
        nativeChanged()
        return
      }
      const selected = elements.find((element) => element.dataset.subtitleKey === track.key)
      if (selected) selected.track.mode = 'showing'
      if (!track.isText || !renderCues) {
        loading = false
        nativeChanged()
        return
      }
      try {
        const asset = stagedAsset ?? await signedBytes(videoId, track.key, signal, expectedRevision)
        const bytes = asset.bytes
        signal.throwIfAborted()
        if (['ass', 'ssa'].includes(track.codec.toLowerCase())) {
          const [
            { default: Subtitles }, worker, wasm, modern, fallback, fontBytes
          ] = await Promise.all([
            import('jassub'),
            import('jassub/dist/jassub-worker.js?url'),
            import('jassub/dist/jassub-worker.wasm?url'),
            import('jassub/dist/jassub-worker-modern.wasm?url'),
            import('jassub/dist/default.woff2?url'),
            stagedFonts ?? loadFonts(videoId, track.fontKeys ?? fonts.map((font) => font.key), asset.sourceRevision, signal)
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
  }
}
