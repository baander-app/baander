import type { PartyMediaObservation, PartyMusicOutput } from '@/features/party/services/party-media-outputs'
import { usePlayerStore } from '../stores/player-store'
import { canSeekStream } from '../stores/player-playback-runtime'
import { getCurrentTime, updateTime } from '../stores/player-time-tracker'
import { audioService } from './audio-service'
import { assignMusicSource } from './music-delivery'
import { createLogger } from '@/shared/lib/logger'

const logger = createLogger('PartyMusicOutput')

interface PartyMusicRuntime {
  elements: [HTMLAudioElement, HTMLAudioElement]
  /** The element the audio graph plays out loud; the party plays its songs there. */
  active: () => HTMLAudioElement | null
  /** Wires the elements into the audio graph that applies the member's equalizer. */
  connect: () => Promise<void>
  /** Cancels a pending preload or crossfade of personal playback. */
  invalidate: () => void
  /** Ends personal playback's ownership of the elements, which silences its own listeners. */
  disown: () => void
}

export interface DisposablePartyMusicOutput extends PartyMusicOutput {
  dispose(): void
}

/** The personal source the party's song replaced in an element, to put back when the party lets go. */
interface DisplacedSource {
  audio: HTMLAudioElement
  src: string
  position: number
  duration: number
}

const aborted = () => new DOMException('The party media request was cancelled.', 'AbortError')

/** Resolves once the element can play its new source; rejects when the source fails. */
function sourceReady(audio: HTMLAudioElement, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const cleanup = () => {
      audio.removeEventListener('canplay', ready)
      audio.removeEventListener('error', failed)
      signal.removeEventListener('abort', cancel)
    }
    const ready = () => {
      cleanup()
      resolve()
    }
    const failed = () => {
      cleanup()
      reject(new Error('The party song could not be loaded.'))
    }
    const cancel = () => {
      cleanup()
      reject(aborted())
    }
    audio.addEventListener('canplay', ready)
    audio.addEventListener('error', failed)
    signal.addEventListener('abort', cancel, { once: true })
    if (audio.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA) ready()
  })
}

/** Resolves once the element stands at the position. */
function seekTo(audio: HTMLAudioElement, position: number, signal: AbortSignal): Promise<void> {
  if (Math.abs(audio.currentTime - position) < 0.01) return Promise.resolve()
  if (!canSeekStream(audio)) return Promise.reject(new Error('This stream cannot seek before it is fully converted.'))
  return new Promise((resolve, reject) => {
    const cleanup = () => {
      audio.removeEventListener('seeked', done)
      audio.removeEventListener('error', failed)
      signal.removeEventListener('abort', cancel)
    }
    const done = () => {
      cleanup()
      resolve()
    }
    const failed = () => {
      cleanup()
      reject(new Error('The party seek failed.'))
    }
    const cancel = () => {
      cleanup()
      reject(aborted())
    }
    audio.addEventListener('seeked', done, { once: true })
    audio.addEventListener('error', failed, { once: true })
    signal.addEventListener('abort', cancel, { once: true })
    try {
      audio.currentTime = position
    } catch (error) {
      cleanup()
      reject(error)
    }
  })
}

/** Puts the personal source back in its element, paused where the party found it. */
function restore(displaced: DisplacedSource): void {
  const { audio, src, position, duration } = displaced
  usePlayerStore.getState().runtimeActions.setDuration(duration)
  updateTime(position)
  const trackId = new URL(src, document.baseURI).searchParams.get('id')
  if (trackId === null) {
    audio.src = src
  } else {
    assignMusicSource(audio, trackId, src)
  }
  audio.load()
  if (position <= 0) return
  const seek = () => {
    audio.removeEventListener('loadedmetadata', seek)
    if (audio.src !== src || !canSeekStream(audio)) return
    try {
      audio.currentTime = position
    } catch (error) {
      logger.warn('The personal track did not return to its position.', error)
    }
  }
  audio.addEventListener('loadedmetadata', seek)
  if (audio.readyState >= HTMLMediaElement.HAVE_METADATA) seek()
}

/**
 * The party's music output over the personal player's two audio elements. While claimed it shows
 * the party's song in the player bar through the time tracker, the duration and the playing flag,
 * which are never persisted; the personal queue stays as it was. Releasing it puts the personal
 * track back in its element, paused where the party found it.
 */
export function createPartyMusicOutput(runtime: PartyMusicRuntime): DisposablePartyMusicOutput {
  let claimed = false
  let displaced: DisplacedSource | null = null
  let restoreView: (() => void) | null = null
  const element = () => runtime.active() ?? runtime.elements[0]
  const shows = (audio: HTMLAudioElement) => claimed && audio === element()
  const showPlaying = (playing: boolean) => {
    usePlayerStore.getState().runtimeActions.observePlaybackState({ isPlaying: playing })
    audioService.setPlayingState(playing)
  }
  const removers = runtime.elements.map(audio => {
    const listeners: Record<string, () => void> = {
      timeupdate: () => {
        if (shows(audio)) updateTime(audio.currentTime)
      },
      durationchange: () => {
        if (shows(audio) && Number.isFinite(audio.duration) && audio.duration > 0) {
          usePlayerStore.getState().runtimeActions.setDuration(audio.duration)
        }
      },
      play: () => {
        if (shows(audio) && !audio.paused) showPlaying(true)
      },
      pause: () => {
        if (shows(audio) && audio.paused) showPlaying(false)
      },
    }
    for (const [name, listener] of Object.entries(listeners)) audio.addEventListener(name, listener)
    return () => {
      for (const [name, listener] of Object.entries(listeners)) audio.removeEventListener(name, listener)
    }
  })
  const observe = (): PartyMediaObservation => {
    const audio = element()
    return {
      position: audio.currentTime,
      paused: audio.paused,
      ended: audio.ended,
      buffering: !audio.paused && audio.readyState < HTMLMediaElement.HAVE_FUTURE_DATA,
      settling: audio.seeking,
    }
  }
  return {
    claim: () => {
      if (claimed) return
      claimed = true
      runtime.invalidate()
      runtime.disown()
      for (const audio of runtime.elements) audio.pause()
      const audio = element()
      displaced = audio.src
        ? {
            audio,
            src: audio.src,
            position: audio.currentTime,
            duration: usePlayerStore.getState().duration,
          }
        : null
      if (displaced === null) {
        const position = getCurrentTime()
        const duration = usePlayerStore.getState().duration
        // Nothing played here: the bar's personal time and length come back as the session left them.
        restoreView = () => {
          usePlayerStore.getState().runtimeActions.setDuration(duration)
          updateTime(position)
        }
      }
      showPlaying(false)
    },
    element,
    load: async (trackId, url, position, signal) => {
      const audio = element()
      for (const other of runtime.elements) other.pause()
      audio.playbackRate = 1
      assignMusicSource(audio, trackId, url)
      audio.load()
      await sourceReady(audio, signal)
      audioService.getProcessor()?.resetProgramme()
      await seekTo(audio, position, signal)
      signal.throwIfAborted()
      if (Number.isFinite(audio.duration) && audio.duration > 0) {
        usePlayerStore.getState().runtimeActions.setDuration(audio.duration)
      }
      updateTime(audio.currentTime)
    },
    play: async () => {
      const audio = element()
      try {
        await runtime.connect()
      } catch (error) {
        logger.warn('The audio graph did not connect; the party song plays without it.', error)
      }
      // A fence of personal playback silences the graph's output until it is rearmed; the party's
      // playback is not personal playback, so it rearms the output it plays through.
      audioService.rearmOutput()
      await audioService.resumeContextIfNeeded()
      await audio.play()
      showPlaying(true)
    },
    pause: () => {
      element().pause()
    },
    seek: (position, signal) => seekTo(element(), position, signal),
    setRate: rate => {
      const audio = element()
      audio.preservesPitch = true
      audio.playbackRate = rate
    },
    observe,
    outputLatency: () => {
      const processor = audioService.getProcessor()
      if (!processor?.isActive || processor.passive) return null
      const latency = processor.context.outputLatency
      return typeof latency === 'number' && Number.isFinite(latency) ? latency : null
    },
    release: () => {
      if (!claimed) return
      claimed = false
      for (const audio of runtime.elements) {
        audio.pause()
        audio.playbackRate = 1
      }
      showPlaying(false)
      if (displaced !== null) {
        restore(displaced)
      } else {
        const audio = element()
        if (audio.src) {
          audio.removeAttribute('src')
          audio.load()
        }
        restoreView?.()
      }
      displaced = null
      restoreView = null
    },
    dispose: () => {
      claimed = false
      removers.forEach(remove => remove())
    },
  }
}
