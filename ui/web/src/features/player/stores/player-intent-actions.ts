import { toast } from 'sonner'
import { playsOutsideSession, requestPlayback, RESTART_AFTER_SECONDS, VOLUME_REPORT_WAIT_MS, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { partyHoldsPlayers, partyPlaysHere } from '@/features/party/services/party-playback-hold'
import { capturePrincipal } from '@/shared/live/ownership'
import type { ClearedQueue, PlayerState, PlayerRuntimeActions, PlayerSliceContext, Track } from './player-types'
import { normalizePlayerPreferences, shownVolume } from './player-preferences-slice'
import { getCurrentTime, updateTime } from './player-time-tracker'
import { leftPosition } from './left-song'

export function musicNavigation(state: PlayerState) {
  return { shuffle: state.shuffle, repeat: state.repeat, shuffleBag: state.shuffleBag,
    unavailablePublicIds: state.queue.filter(track => track.available === false).map(track => track.publicId) }
}

const isSameQueue = (first: Track[], second: Track[]) =>
  first.length === second.length && first.every((track, index) => track.publicId === second[index].publicId)

/** What is left of a cleared queue once the player shows `queue`. */
export function followClearedQueue(cleared: ClearedQueue | null, queue: Track[]): ClearedQueue | null {
  if (!cleared) return null
  if (!queue.length) return cleared.stage === 'clearing' ? { ...cleared, stage: 'empty' } : cleared
  // While the device has yet to empty its queue, the same tracks may be shown again.
  return cleared.stage === 'clearing' && isSameQueue(queue, cleared.queue) ? cleared : null
}

export function createPlayerIntentActions({ get, commit }: PlayerSliceContext, runtime: PlayerRuntimeActions): Partial<PlayerRuntimeActions> & Pick<PlayerState, 'undoClearQueue' | 'playQueueIndex'> {
  let mutedVolume: number | undefined
  let volumeWait: ReturnType<typeof setTimeout> | undefined
  let lastClear = 0
  const submit = (intent: PlaybackIntent, onFailure?: () => void) => {
    // Something else is to play, so an emptied queue is only its beginning.
    if (intent.action === 'load' && get().clearedQueue?.stage === 'clearing') commit({ clearedQueue: null })
    requestPlayback(intent).catch((error: unknown) => {
      onFailure?.()
      toast.error('Playback request failed', {
        description: error instanceof Error ? error.message : 'The playback connection is unavailable.',
      })
    })
  }
  const requestVolume = (volume: number) => {
    if (playsOutsideSession()) {
      runtime.applyPreferences({ volume, muted: false })
      return
    }
    commit({ requestedVolume: volume })
    clearTimeout(volumeWait)
    const wait = volumeWait = setTimeout(() => commit({ requestedVolume: null }), VOLUME_REPORT_WAIT_MS)
    submit({ action: 'volume', volume: volume / 100 }, () => {
      if (volumeWait !== wait) return
      clearTimeout(wait)
      commit({ requestedVolume: null })
    })
  }
  const setMuted = (muted: boolean) => {
    const audible = shownVolume(get())
    if (muted && audible > 0) mutedVolume = audible
    requestVolume(muted ? 0 : mutedVolume ?? (get().volume || 75))
  }
  const load = (queue: Track[], index: number, position = 0, desiredState: 'playing' | 'paused' = 'playing') => {
    const track = queue[index]
    if (!track || track.available === false) return
    submit({ action: 'load', media: { kind: 'song', publicId: track.publicId },
      queue: queue.map(item => item.publicId), currentTrackIndex: index, position, desiredState })
  }
  const queueToRestore = (): ClearedQueue | null => {
    const { queue, currentIndex, currentTrack, isPlaying } = get()
    if (!queue.length) return null
    // While a party's song plays here, the position and state shown are the party's.
    const isKnown = currentTrack && currentTrack.available !== false && !partyHoldsPlayers('song')
    return { stage: 'clearing', queue, currentIndex: Math.max(0, currentIndex), owner: capturePrincipal(),
      ...(isKnown ? { playback: { position: Math.max(0, getCurrentTime()), desiredState: isPlaying ? 'playing' as const : 'paused' as const } } : {}) }
  }
  const occurrenceAt = (queue: Track[], index: number) => queue.slice(0, index).filter(track => track.publicId === queue[index].publicId).length
  const playTrack = (track: Track, requestedQueue?: Track[]) => {
    if (track.available === false) return
    if (!requestedQueue) {
      submit({ action: 'load', media: { kind: 'song', publicId: track.publicId }, position: 0, desiredState: 'playing' })
      return
    }
    let queue = requestedQueue.filter(item => item.available !== false)
    let index = queue.findIndex(item => item.publicId === track.publicId)
    if (index < 0) { queue = [...queue, track]; index = queue.length - 1 }
    load(queue, index)
  }
  /** The shown song and where it goes on while the session holds a film, or null while the session holds the song. */
  const songBesideFilm = () => {
    const { leftSong, currentTrack } = get()
    if (!leftSong || !currentTrack || partyPlaysHere()) return null
    return { publicId: currentTrack.publicId, position: leftPosition(leftSong, currentTrack) }
  }
  const seekTo = (position: number) => {
    const song = songBesideFilm()
    if (!song) {
      submit({ action: 'seek', position })
      return
    }
    commit({ leftSong: { ...song, position, owner: capturePrincipal() } })
    updateTime(position)
  }
  return {
    playTrack,
    playTrackFromList: (songs, position) => {
      const track = songs[position]
      if (Number.isInteger(position) && track) playTrack(track, songs)
    },
    playQueueIndex: index => {
      const { queue } = get()
      const track = queue[index]
      if (!track || track.available === false) return
      submit({ action: 'load', media: { kind: 'song', publicId: track.publicId }, occurrence: occurrenceAt(queue, index),
        position: 0, desiredState: 'playing' })
    },
    setIsPlaying: playing => {
      const song = playing ? songBesideFilm() : null
      submit(song ? { action: 'play', song } : { action: playing ? 'play' : 'pause' })
    },
    seekTo: position => { if (Number.isFinite(position)) seekTo(Math.max(0, position)) },
    playNext: () => submit({ action: 'next', navigation: musicNavigation(get()) }),
    playPrevious: () => {
      if ((songBesideFilm()?.position ?? 0) > RESTART_AFTER_SECONDS) seekTo(0)
      else submit({ action: 'previous', navigation: musicNavigation(get()) })
    },
    replayCurrentTrack: () => {
      const track = get().currentTrack
      if (track) submit({ action: 'load', media: { kind: 'song', publicId: track.publicId }, position: 0, desiredState: 'playing' })
    },
    restoreQueue: (queue, index, position) => {
      if (!queue.length) { submit({ action: 'queue', operation: { type: 'clear' } }); return }
      const selected = Number.isInteger(index) ? Math.max(0, Math.min(queue.length - 1, index)) : 0
      load(queue, selected, Number.isFinite(position) ? Math.max(0, position) : 0, 'paused')
    },
    clearQueue: () => {
      const clear = ++lastClear
      // The second of two clears finds the queue half gone.
      if (get().queue.length && get().clearedQueue?.stage !== 'clearing') commit({ clearedQueue: queueToRestore() })
      submit({ action: 'queue', operation: { type: 'clear' } }, () => {
        if (clear === lastClear && get().clearedQueue?.stage === 'clearing') commit({ clearedQueue: null })
      })
    },
    undoClearQueue: () => {
      const { clearedQueue } = get()
      if (clearedQueue?.stage !== 'empty') return
      commit({ clearedQueue: { ...clearedQueue, stage: 'undoing' } })
      const { queue, currentIndex, playback } = clearedQueue
      submit({ action: 'queue', operation: { type: 'restore', tracks: queue.map(track => track.publicId), currentTrackIndex: currentIndex, playback } },
        () => { if (get().clearedQueue?.stage === 'undoing') commit({ clearedQueue }) })
    },
    addToQueue: track => {
      if (track.available === false) return
      submit({ action: 'queue', operation: { type: 'append', tracks: [track.publicId] } })
    },
    insertAfterCurrent: tracks => {
      const state = get()
      const ids = tracks.filter(track => track.available !== false).map(track => track.publicId)
      if (!ids.length) return
      submit({ action: 'queue', operation: { type: 'insert', tracks: ids,
        afterPublicId: state.currentTrack?.publicId ?? null,
        afterOccurrence: state.currentIndex < 0 ? 0 : occurrenceAt(state.queue, state.currentIndex) } })
    },
    reorderQueue: (from, to) => {
      const state = get()
      if (!Number.isInteger(from) || !Number.isInteger(to) || from < 0 || to < 0 || from >= state.queue.length || to >= state.queue.length || from === to) return
      const remaining = state.queue.filter((_, index) => index !== from)
      const before = remaining[to]
      submit({ action: 'queue', operation: { type: 'reorder', publicId: state.queue[from].publicId,
        occurrence: occurrenceAt(state.queue, from), beforePublicId: before?.publicId ?? null,
        beforeOccurrence: before ? occurrenceAt(remaining, to) : 0 } })
    },
    removeFromQueue: index => {
      const state = get()
      if (!Number.isInteger(index) || index < 0 || index >= state.queue.length) return
      submit({ action: 'queue', operation: { type: 'remove', publicId: state.queue[index].publicId,
        occurrence: occurrenceAt(state.queue, index) } })
    },
    setVolume: volume => {
      if (!Number.isFinite(volume)) return
      const next = normalizePlayerPreferences({ volume }, get()).volume
      mutedVolume = undefined
      requestVolume(next)
    },
    setMuted,
    toggleMute: () => setMuted(shownVolume(get()) > 0),
    applyPreferences: preferences => {
      const { volume, muted, ...local } = preferences
      runtime.applyPreferences(local)
      if (volume !== undefined || muted !== undefined) {
        const next = normalizePlayerPreferences(preferences, get())
        submit({ action: 'volume', volume: next.muted ? 0 : next.volume / 100 })
      }
    },
  }
}
