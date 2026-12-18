import { useEffect, useRef } from 'react'
import i18n from 'i18next'
import { usePlayerStore, resolveNextIndex } from '@/features/player/stores/player-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { getCurrentTime, subscribe as subscribeToTime } from '@/features/player/stores/player-time-tracker'
import { useVideoPresentation, type VideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { currentQueueItem } from '@/features/party/party-state'
import {
  partyPlaybackHold,
  subscribePartyPlaybackHold,
  usePartyPlaybackHold,
  type PartyPlaybackHold,
} from '@/features/party/services/party-playback-hold'
import { usePartyStore } from '@/features/party/stores/party-store'
import { apiPath } from '@/shared/api-client/api-path'
import { getGetPartyItemArtworkUrl, type PartySessionResource } from '@/shared/api-client/gen/endpoints'
import translations from '@/shared/i18n/locales/en/translation.json'
import { useImageBlob } from './use-image-blob'

const SEEK_OFFSET = 10 // seconds

type MediaSource = 'player' | 'radio' | null

/** The party item the operating system's media controls show while the party plays in this tab. */
interface PartyMediaView {
  /** Changes when the party or its current item changes. */
  key: string
  partyId: string
  /** The current queue item; null between items. */
  itemId: string | null
  title: string
  artist: string
  /** The party's kind, which stands where a song's album would. */
  album: string
  video: boolean
}

/** The party's state while it is the party that holds this tab's players. */
function heldParty(hold: PartyPlaybackHold | null, party: PartySessionResource | null): PartySessionResource | null {
  return hold !== null && party !== null && party.publicId === hold.partyId ? party : null
}

/**
 * The party this tab plays, with its current item; null while the party holds none of this tab's
 * players. Between items the party's kind stands in for a title, never the personal track.
 */
function playedPartyItem(): PartyMediaView | null {
  const hold = partyPlaybackHold()
  if (hold === null) return null
  const shown = heldParty(hold, usePartyStore.getState().party)
  const kind = shown?.kind ?? (hold.takes === 'video' ? 'watch_party' : 'jam')
  const label = i18n.t(`party.kind.${kind}`, { defaultValue: translations.party.kind[kind] })
  const item = shown === null ? null : currentQueueItem(shown)
  return {
    key: `${hold.partyId}:${item?.publicId ?? ''}`,
    partyId: hold.partyId,
    itemId: item?.publicId ?? null,
    title: item?.title ?? label,
    artist: item?.subtitle ?? '',
    album: label,
    video: hold.takes === 'video',
  }
}

/**
 * The current party item's artwork route while the party plays in this tab. The route needs the
 * signed-in client, which the operating system's fetch lacks, so the controls get the image as an
 * object URL that the shared authenticated image reader owns.
 */
function usePartyArtworkSource(): string | null {
  const hold = usePartyPlaybackHold()
  const party = usePartyStore(state => state.party)
  const shown = heldParty(hold, party)
  const item = shown === null ? null : currentQueueItem(shown)
  return shown === null || item === null ? null : getGetPartyItemArtworkUrl(shown.publicId, item.publicId)
}

function setPartyMetadata(view: PartyMediaView, artwork: string | null) {
  navigator.mediaSession!.metadata = new MediaMetadata({
    title: view.title,
    artist: view.artist,
    album: view.album,
    artwork: artwork === null ? [] : [{ src: artwork }],
  })
}

function buildRadioArtwork(logo: string | null): MediaImage[] {
  if (!logo) return []
  return [{ src: logo, sizes: '512x512', type: 'image/png' }]
}

function setPlayerMetadata(track: {
  title: string
  artistName?: string
  albumName?: string
  albumPublicId?: string
}, artwork: string | null) {
  navigator.mediaSession!.metadata = new MediaMetadata({
    title: track.title,
    artist: track.artistName ?? '',
    album: track.albumName ?? '',
    artwork: artwork ? [{ src: artwork, sizes: '512x512' }] : [],
  })
}

function setRadioMetadata(station: { name: string; logo: string | null }) {
  navigator.mediaSession!.metadata = new MediaMetadata({
    title: station.name,
    artist: 'Radio',
    artwork: buildRadioArtwork(station.logo),
  })
}

function clearMetadata() {
  navigator.mediaSession!.metadata = null
}

function isEndOfQueue(): boolean {
  const { queue, currentIndex, shuffle, repeat, shuffleBag } = usePlayerStore.getState()
  if (!queue.length || !usePlayerStore.getState().currentTrack) return true
  return resolveNextIndex(queue, currentIndex, shuffle, repeat, shuffleBag) === null
}

export function useMediaSession() {
  const sourceRef = useRef<MediaSource>(null)
  const artworkSource = usePartyArtworkSource()
  const artwork = useImageBlob(artworkSource).src
  const personalAlbumId = usePlayerStore(state => state.currentTrack?.albumPublicId ?? null)
  const personalArtworkSource = personalAlbumId ? `${apiPath`/api/albums/${personalAlbumId}/cover`}?preset=small` : null
  const personalArtwork = useImageBlob(personalArtworkSource).src
  const artworkRef = useRef<{ source: string | null; src: string | null }>({ source: null, src: null })
  const personalArtworkRef = useRef<{ albumId: string | null; src: string | null }>({
    albumId: null,
    src: null,
  })
  const showArtworkRef = useRef<() => void>(() => undefined)
  const personalArtworkFor = (albumId?: string) => {
    const current = personalArtworkRef.current
    return albumId && current.albumId === albumId ? current.src : null
  }
  useEffect(() => {
    personalArtworkRef.current = { albumId: personalAlbumId, src: personalArtwork }
  }, [personalAlbumId, personalArtwork])

  useEffect(() => {
    if (!('mediaSession' in navigator)) return
    const ms = navigator.mediaSession!
    // The party item shown while the party plays in this tab; the personal writers below leave
    // the controls alone meanwhile.
    let party: PartyMediaView | null = null

    // --- Position state ---
    function updateVideoPositionState(state: Pick<VideoPresentation, 'currentTime' | 'duration'>) {
      const duration = state.duration
      if (!isFinite(duration) || duration <= 0) return
      try {
        ms.setPositionState({ duration, playbackRate: 1, position: Math.min(state.currentTime, duration) })
      } catch {
        // setPositionState can throw on some browsers with invalid values
      }
    }

    function updatePositionState() {
      // A jam plays in the personal player's elements and keeps its clock; a watch party's video does not.
      if (party?.video) {
        updateVideoPositionState(useVideoPresentation.getState())
        return
      }
      const state = usePlayerStore.getState()
      const duration = state.duration
      if (!isFinite(duration) || duration <= 0) return
      const position = Math.min(getCurrentTime(), duration)
      try {
        ms.setPositionState({ duration, playbackRate: 1, position })
      } catch {
        // setPositionState can throw on some browsers with invalid values
      }
    }

    // --- Dynamic handler swap ---
    function updateHandlerSet(source: MediaSource) {
      if (source === 'radio') {
        // Hide skip/seek controls for radio
        ms.setActionHandler('nexttrack', null)
        ms.setActionHandler('previoustrack', null)
        ms.setActionHandler('seekto', null)
        ms.setActionHandler('seekforward', null)
        ms.setActionHandler('seekbackward', null)
      } else if (source === 'player') {
        // Full handler set for player
        ms.setActionHandler('nexttrack', () => {
          usePlayerStore.getState().playNext()
        })
        ms.setActionHandler('previoustrack', () => {
          usePlayerStore.getState().playPrevious()
        })
        ms.setActionHandler('seekto', (details) => {
          if (details.seekTime != null) {
            usePlayerStore.getState().seekTo(details.seekTime)
            updatePositionState()
          }
        })
        ms.setActionHandler('seekforward', (details) => {
          const offset = details.seekOffset ?? SEEK_OFFSET
          usePlayerStore.getState().seekTo(getCurrentTime() + offset)
          updatePositionState()
        })
        ms.setActionHandler('seekbackward', (details) => {
          const offset = details.seekOffset ?? SEEK_OFFSET
          usePlayerStore.getState().seekTo(Math.max(0, getCurrentTime() - offset))
          updatePositionState()
        })
      }
    }

    // --- Action handlers (source-agnostic) ---
    ms.setActionHandler('play', () => {
      if (sourceRef.current === 'radio') {
        useRadioStore.getState().setIsPlaying(true)
      } else {
        usePlayerStore.getState().setIsPlaying(true)
      }
    })

    ms.setActionHandler('pause', () => {
      if (sourceRef.current === 'radio') {
        useRadioStore.getState().setIsPlaying(false)
      } else {
        usePlayerStore.getState().setIsPlaying(false)
      }
    })

    ms.setActionHandler('stop', () => {
      // Soft stop = pause
      if (sourceRef.current === 'radio') {
        useRadioStore.getState().setIsPlaying(false)
      } else {
        usePlayerStore.getState().setIsPlaying(false)
      }
    })

    // Register initial player handler set (will be swapped by subscriptions)
    updateHandlerSet('player')

    // --- Subscribe to player store (identity comparison on publicId) ---
    let lastTrackPublicId: string | null =
      usePlayerStore.getState().currentTrack?.publicId ?? null

    const unsubPlayer = usePlayerStore.subscribe((state, prevState) => {
      // Radio takes priority — skip player updates when radio is active
      const radioState = useRadioStore.getState()
      if (radioState.activeStation && radioState.isPlaying) return

      const trackId = state.currentTrack?.publicId ?? null
      const trackChanged = trackId !== lastTrackPublicId

      // React 18 auto-batching merges pause→playNext; no debounce required

      // While the party plays here its item stays on the controls; the track returns when the party lets go.
      if (trackChanged && party !== null) {
        lastTrackPublicId = trackId
      } else if (trackChanged) {
        lastTrackPublicId = trackId
        if (trackId && state.currentTrack) {
          sourceRef.current = 'player'
          setPlayerMetadata(state.currentTrack, personalArtworkFor(state.currentTrack.albumPublicId))
          updateHandlerSet('player')
          updatePositionState()
        } else {
          sourceRef.current = null
          clearMetadata()
        }
      }

      // Playback state. A jam's song shows in the player's playing flag; a watch party's video does not.
      if (state.isPlaying !== prevState.isPlaying && !party?.video) {
        if (!state.isPlaying && party === null && isEndOfQueue()) {
          ms.playbackState = 'none'
        } else {
          ms.playbackState = state.isPlaying ? 'playing' : 'paused'
        }
        // Update position state when playback resumes
        if (state.isPlaying) {
          updatePositionState()
        }
      }
    })

    // --- Subscribe to radio store (identity comparison on stationId) ---
    let lastStationId: string | null =
      useRadioStore.getState().activeStation?.publicId ?? null

    const unsubRadio = useRadioStore.subscribe((state, prevState) => {
      const stationId = state.activeStation?.publicId ?? null
      const stationChanged = stationId !== lastStationId
      if (party !== null) {
        lastStationId = stationId
        return
      }

      // Evaluate playback state BEFORE nullifying sourceRef (fixes radio stop race)
      if (state.isPlaying !== prevState.isPlaying) {
        const wasActiveSource = sourceRef.current === 'radio'
        if (wasActiveSource) {
          ms.playbackState = state.isPlaying ? 'playing' : 'paused'
        }
      }

      if (stationChanged) {
        lastStationId = stationId
        if (stationId && state.activeStation) {
          sourceRef.current = 'radio'
          setRadioMetadata(state.activeStation)
          updateHandlerSet('radio')
        } else {
          sourceRef.current = null
          clearMetadata()
          ms.playbackState = 'none'
        }
      }
    })

    // --- Position state subscription (rides existing ~4Hz cadence) ---
    const unsubTime = subscribeToTime(() => {
      if (sourceRef.current === 'player' && !party?.video) {
        updatePositionState()
      }
    })

    // --- Personal playback: the radio while it plays, else the player's track ---
    function showPersonal(initial: boolean) {
      const playerState = usePlayerStore.getState()
      const radioState = useRadioStore.getState()
      if (radioState.activeStation && radioState.isPlaying) {
        sourceRef.current = 'radio'
        setRadioMetadata(radioState.activeStation)
        updateHandlerSet('radio')
        ms.playbackState = 'playing'
      } else if (playerState.currentTrack) {
        sourceRef.current = 'player'
        setPlayerMetadata(playerState.currentTrack, personalArtworkFor(playerState.currentTrack.albumPublicId))
        updateHandlerSet('player')
        ms.playbackState = playerState.isPlaying ? 'playing' : 'paused'
        if (playerState.isPlaying) {
          updatePositionState()
        }
      } else if (!initial) {
        sourceRef.current = null
        clearMetadata()
        ms.playbackState = 'none'
      }
    }

    // --- Party playback: the party's item while the party plays in this tab ---
    function partyArtwork(view: PartyMediaView): string | null {
      const { source, src } = artworkRef.current
      return view.itemId !== null && source === getGetPartyItemArtworkUrl(view.partyId, view.itemId) ? src : null
    }

    showArtworkRef.current = () => {
      if (party !== null) {
        setPartyMetadata(party, partyArtwork(party))
      } else if (sourceRef.current === 'player') {
        const track = usePlayerStore.getState().currentTrack
        if (track) setPlayerMetadata(track, personalArtworkFor(track.albumPublicId))
      }
    }

    function showPartyPlayback(view: PartyMediaView) {
      const video = useVideoPresentation.getState()
      if (!view.video || video.party !== view.partyId) return
      ms.playbackState = video.state === 'playing' ? 'playing' : 'paused'
      updateVideoPositionState(video)
    }

    function refreshParty() {
      const next = playedPartyItem()
      if (next?.key === party?.key) return
      party = next
      if (next === null) {
        showPersonal(false)
        return
      }
      // The player's transport and seek handlers reach the party, which takes their intents.
      sourceRef.current = 'player'
      updateHandlerSet('player')
      setPartyMetadata(next, partyArtwork(next))
      showPartyPlayback(next)
    }

    const unsubParty = usePartyStore.subscribe(refreshParty)
    const unsubHold = subscribePartyPlaybackHold(refreshParty)
    const unsubVideo = useVideoPresentation.subscribe((state, prevState) => {
      if (!party?.video || state.party !== party.partyId) return
      if (state.state !== prevState.state || state.party !== prevState.party) {
        ms.playbackState = state.state === 'playing' ? 'playing' : 'paused'
      }
      if (state.currentTime !== prevState.currentTime || state.duration !== prevState.duration) {
        updateVideoPositionState(state)
      }
    })

    // --- Initialize from current state on mount ---
    showPersonal(true)
    refreshParty()

    return () => {
      unsubPlayer()
      unsubRadio()
      unsubTime()
      unsubParty()
      unsubHold()
      unsubVideo()
      showArtworkRef.current = () => undefined
      ms.setActionHandler('play', null)
      ms.setActionHandler('pause', null)
      ms.setActionHandler('stop', null)
      ms.setActionHandler('nexttrack', null)
      ms.setActionHandler('previoustrack', null)
      ms.setActionHandler('seekto', null)
      ms.setActionHandler('seekforward', null)
      ms.setActionHandler('seekbackward', null)
      ms.metadata = null
    }
  }, [])

  useEffect(() => {
    artworkRef.current = { source: artworkSource, src: artwork }
    showArtworkRef.current()
  }, [artworkSource, artwork, personalArtworkSource, personalArtwork])
}
