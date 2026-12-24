import type { MediaPlayerClass } from 'dashjs'
import { frameLabel } from './frame-label'
import type { AttachmentOptions } from './hls-playback'
import { observeNativeSubtitleTiming } from './native-subtitle-timing'
import { observeSubtitleSelection } from './subtitle-selection'

export function attachDashPlayback(options: AttachmentOptions): () => void {
  const { video, url, position, getSubtitlePreference, onSubtitlePreferenceChange } = options
  let disposed = false
  let instance: MediaPlayerClass | undefined
  let subtitles = options.manageSubtitles !== false && getSubtitlePreference && onSubtitlePreferenceChange
    ? observeSubtitleSelection({
      video, getPreference: getSubtitlePreference, onChange: onSubtitlePreferenceChange,
      onChoices: options.onSubtitleChoices
    })
    : null
  let subtitlesReleased = false
  const releaseSubtitles = () => {
    if (subtitlesReleased) return
    subtitlesReleased = true
    const previous = subtitles
    subtitles = null
    previous?.dispose()
    instance?.enableText(false)
  }
  const stopTiming = observeNativeSubtitleTiming(video)
  const dispose = () => {
    if (disposed) return
    disposed = true
    stopTiming()
    subtitles?.dispose()
    instance?.destroy()
  }
  const fail = (reason?: 'network') => {
    if (disposed) return
    try {
      options.onError(reason)
    } finally {
      dispose()
    }
  }
  import('dashjs').then(({ MediaPlayer }) => {
    if (disposed) return
    const player = MediaPlayer().create()
    instance = player
    const updateChoices = () => {
      if (disposed) return
      const choices = player.getRepresentationsByType('video').map(rep => ({
        id: rep.id,
        label: frameLabel(rep) ?? `${Math.round(rep.bandwidth / 1000)} kbps`
      }))
      options.onQualityChoices?.(choices, frameLabel(player.getCurrentRepresentationForType('video') ?? {}))
    }
    const setQuality = (id: string) => {
      if (disposed) return
      const manual = id !== 'auto' && player.getRepresentationsByType('video').some(rep => rep.id === id)
      player.updateSettings({ streaming: { abr: { autoSwitchBitrate: { video: !manual } } } })
      if (manual) player.setRepresentationForTypeById('video', id)
    }
    player.on(MediaPlayer.events.STREAM_INITIALIZED, () => {
      if (disposed) return
      setQuality(options.getQualityPreference?.() ?? 'auto')
      updateChoices()
      options.onPresentationControls?.({ setQuality, refreshSubtitles: () => subtitles?.refresh(), releaseSubtitles })
      subtitles?.ready()
      options.onReady()
    })
    player.on(MediaPlayer.events.QUALITY_CHANGE_RENDERED, updateChoices)
    player.on(MediaPlayer.events.ERROR, event => {
      const error = event.error
      const network = error === 'download' || (typeof error === 'object' && (
        error.code === MediaPlayer.errors.MANIFEST_LOADER_LOADING_FAILURE_ERROR_CODE ||
        error.code === MediaPlayer.errors.FRAGMENT_LOADER_LOADING_FAILURE_ERROR_CODE
      ))
      fail(network ? 'network' : undefined)
    })
    player.initialize(video, url, false, position)
  }).catch(() => fail())
  return dispose
}
