import { useEffect, useRef } from 'react'
import i18n from 'i18next'
import { usePlayerStore, resolveNextIndex } from '@/features/player/stores/player-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { SECONDS_AHEAD, SECONDS_BACK, shownTime as shownBookTime, spokenControls } from '@/features/player/services/spoken-controls'
import { getCurrentTime, spokenTime, subscribe as subscribeToTime } from '@/features/player/stores/player-time-tracker'
import { shownRate, useSpokenStore } from '@/features/player/stores/spoken-store'
import { chapterAt } from '@/features/session/services/spoken-item'
import { shownVideoPosition, skipVideo } from '@/features/catalog/services/video-skip'
import { useVideoPresentation, type VideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { currentQueueItem } from '@/features/party/party-state'
import {
  partyPlaybackHold,
  subscribePartyPlaybackHold,
  usePartyPlaybackHold,
  type PartyPlaybackHold,
} from '@/features/party/services/party-playback-hold'
import { usePartyStore } from '@/features/party/stores/party-store'
import { requestPlayback } from '@/features/session/services/playback-execution'
import { apiPath } from '@/shared/api-client/api-path'
import { getGetPartyItemArtworkUrl, type PartySessionResource } from '@/shared/api-client/gen/endpoints'
import translations from '@/shared/i18n/locales/en/translation.json'
import { useImageBlob } from './use-image-blob'

const SEEK_OFFSET = 10 // seconds

type MediaSource = 'player' | 'radio' | null

/**
 * What the operating system's media controls show instead of the radio or the personal track: the
 * party's item while the party plays in this tab, the video the member watches here, or the book.
 */
interface MediaView {
  /** Changes when the view names something else. */
  key: string
  title: string
  artist: string
  /** The party's kind, which stands where a song's album would. */
  album: string
  /** The picture's address, which may be a first-party `/api` one. */
  artwork: string | null
  /** The party that plays; null for the member's own video or book. */
  partyId: string | null
  /** Whether the video player plays it, whose clock and state then count. */
  video: boolean
  /** Whether it is a book or an episode, which has a clock and commands of its own. */
  spoken: boolean
}

/** The party's state while it is the party that holds this tab's players. */
function heldParty(hold: PartyPlaybackHold | null, party: PartySessionResource | null): PartySessionResource | null {
  return hold !== null && party !== null && party.publicId === hold.partyId ? party : null
}

/**
 * The party this tab plays, with its current item; null while the party holds none of this tab's
 * players. Between items the party's kind stands in for a title, never the personal track.
 */
function playedPartyItem(): MediaView | null {
  const hold = partyPlaybackHold()
  if (hold === null) return null
  const shown = heldParty(hold, usePartyStore.getState().party)
  const kind = shown?.kind ?? (hold.takes === 'video' ? 'watch_party' : 'jam')
  const label = i18n.t(`party.kind.${kind}`, { defaultValue: translations.party.kind[kind] })
  const item = shown === null ? null : currentQueueItem(shown)
  return {
    key: `${hold.partyId}:${item?.publicId ?? ''}`,
    partyId: hold.partyId,
    title: item?.title ?? label,
    artist: item?.subtitle ?? '',
    album: label,
    artwork: item === null ? null : getGetPartyItemArtworkUrl(hold.partyId, item.publicId),
    video: hold.takes === 'video',
    spoken: false,
  }
}

/** The video the member watches in this tab; null while it plays elsewhere, or while the radio plays. */
function watchedVideo(): MediaView | null {
  const { presented, videoId, party } = useVideoPresentation.getState()
  const radio = useRadioStore.getState()
  if (presented === null || party !== null || videoId !== presented.videoId) return null
  if (radio.activeStation && radio.isPlaying) return null
  const { title, artwork } = presented
  return { key: `${videoId}:${artwork}:${title}`, partyId: null, title, artist: '', album: '', artwork, video: true, spoken: false }
}

/** The chapter that the player stands in; null without a book or an episode, or while the radio plays. */
function openBook(): MediaView | null {
  const { item } = useSpokenStore.getState()
  const radio = useRadioStore.getState()
  if (item === null || (radio.activeStation && radio.isPlaying)) return null
  const { index, title } = chapterAt(item, spokenTime.current())
  return {
    key: `${item.publicId}:${index}`,
    partyId: null,
    title: title ?? item.title,
    artist: item.byline ?? '',
    album: title === null ? '' : item.title,
    artwork: item.coverUrl,
    video: false,
    spoken: true,
  }
}

const isFirstParty = (artwork: string) => artwork.startsWith('/api/')

/**
 * The first-party artwork route of the current party item, or else of the video the cinema
 * presents, or of the book that is open. The route needs the signed-in client, which the operating system's fetch lacks, so the
 * controls get the image as an object URL that the shared authenticated image reader owns.
 */
function useViewArtworkSource(): string | null {
  const presented = useVideoPresentation(state => state.presented?.artwork ?? null)
  const cover = useSpokenStore(state => state.item?.coverUrl ?? null)
  const hold = usePartyPlaybackHold()
  const party = usePartyStore(state => state.party)
  const shown = heldParty(hold, party)
  const item = shown === null ? null : currentQueueItem(shown)
  if (shown !== null) return item === null ? null : getGetPartyItemArtworkUrl(shown.publicId, item.publicId)
  return presented !== null && isFirstParty(presented) ? presented : cover
}

function setViewMetadata(view: MediaView, artwork: string | null) {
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
  const artworkSource = useViewArtworkSource()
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
    // The view that holds the controls; the writers of the radio and the personal track below leave
    // them alone meanwhile.
    let view: MediaView | null = null

    // --- Position state ---
    function updateVideoPositionState(state: VideoPresentation) {
      const duration = state.duration
      if (!isFinite(duration) || duration <= 0) return
      try {
        ms.setPositionState({ duration, playbackRate: 1, position: Math.min(shownVideoPosition(state), duration) })
      } catch {
        // setPositionState can throw on some browsers with invalid values
      }
    }

    function updateBookPositionState() {
      const { item, ...rates } = useSpokenStore.getState()
      if (item === null) return
      const time = spokenTime.current()
      const { start, end } = chapterAt(item, time)
      try {
        ms.setPositionState({ duration: end - start, playbackRate: shownRate(rates), position: Math.min(time, end) - start })
      } catch {
        // setPositionState can throw on some browsers with invalid values
      }
    }

    function updatePositionState() {
      if (view?.spoken) {
        updateBookPositionState()
        return
      }
      // A jam plays in the personal player's elements and keeps its clock; a video does not.
      if (view?.video) {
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

    /** The member's own video takes their controls itself; a party takes them through the player's. */
    const watching = () => view !== null && view.partyId === null && !view.spoken
    const reportVideoError = useVideoPresentation.getState().reportError

    function setPlaying(playing: boolean) {
      if (sourceRef.current === 'radio') useRadioStore.getState().setIsPlaying(playing)
      else if (view?.spoken) spokenControls.setPlaying(playing)
      else if (watching()) requestPlayback({ action: playing ? 'play' : 'pause' }).catch(reportVideoError)
      else usePlayerStore.getState().setIsPlaying(playing)
    }

    function seekTo(position: number) {
      const { duration } = useVideoPresentation.getState()
      if (watching()) skipVideo(Math.max(0, duration > 0 ? Math.min(duration, position) : position)).catch(reportVideoError)
      else usePlayerStore.getState().seekTo(Math.max(0, position))
      updatePositionState()
    }

    const shownPosition = () => view?.video ? shownVideoPosition(useVideoPresentation.getState()) : getCurrentTime()

    /** The controls show the chapter, so a place on them is one in the chapter. */
    function setBookHandlers() {
      const { item } = useSpokenStore.getState()
      ms.setActionHandler('nexttrack', item !== null && item.chapters.length > 1 ? () => spokenControls.nextChapter() : null)
      ms.setActionHandler('previoustrack', () => spokenControls.previousChapter())
      ms.setActionHandler('seekforward', ({ seekOffset }) => spokenControls.skip(seekOffset ?? SECONDS_AHEAD))
      ms.setActionHandler('seekbackward', ({ seekOffset }) => spokenControls.skip(-(seekOffset ?? SECONDS_BACK)))
      ms.setActionHandler('seekto', ({ seekTime }) => {
        const { item: open } = useSpokenStore.getState()
        if (open !== null && seekTime != null) spokenControls.seek(chapterAt(open, shownBookTime()).start + seekTime)
      })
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
      } else if (view?.spoken) {
        setBookHandlers()
      } else if (source === 'player') {
        // Full handler set for player. A video has no track after it: Next would end it for a song
        // of the queue, and Previous starts it over.
        ms.setActionHandler('nexttrack', watching() ? null : () => {
          usePlayerStore.getState().playNext()
        })
        ms.setActionHandler('previoustrack', () => {
          if (watching()) seekTo(0)
          else usePlayerStore.getState().playPrevious()
        })
        ms.setActionHandler('seekto', (details) => {
          if (details.seekTime != null) seekTo(details.seekTime)
        })
        ms.setActionHandler('seekforward', (details) => {
          seekTo(shownPosition() + (details.seekOffset ?? SEEK_OFFSET))
        })
        ms.setActionHandler('seekbackward', (details) => {
          seekTo(shownPosition() - (details.seekOffset ?? SEEK_OFFSET))
        })
      }
    }

    // --- Action handlers (source-agnostic) ---
    ms.setActionHandler('play', () => setPlaying(true))
    ms.setActionHandler('pause', () => setPlaying(false))
    // Soft stop = pause
    ms.setActionHandler('stop', () => setPlaying(false))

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

      // A view stays on the controls while it holds them; the track returns when it lets go.
      if (trackChanged && view !== null) {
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

      // Playback state. A jam's song shows in the player's playing flag; a video and a book do not.
      if (state.isPlaying !== prevState.isPlaying && !view?.video && !view?.spoken) {
        if (!state.isPlaying && view === null && isEndOfQueue()) {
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
      if (view !== null) {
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
      if (sourceRef.current === 'player' && !view?.video) {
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

    // --- What takes the controls from personal playback ---
    function viewArtwork({ artwork }: MediaView): string | null {
      if (artwork === null || !isFirstParty(artwork)) return artwork
      const { source, src } = artworkRef.current
      return source === artwork ? src : null
    }

    showArtworkRef.current = () => {
      if (view !== null) {
        setViewMetadata(view, viewArtwork(view))
      } else if (sourceRef.current === 'player') {
        const track = usePlayerStore.getState().currentTrack
        if (track) setPlayerMetadata(track, personalArtworkFor(track.albumPublicId))
      }
    }

    function showVideoPlayback({ video: isVideo, partyId }: MediaView) {
      const video = useVideoPresentation.getState()
      if (!isVideo || video.party !== partyId) return
      ms.playbackState = video.state === 'playing' ? 'playing' : 'paused'
      updateVideoPositionState(video)
    }

    function showBookPlayback() {
      ms.playbackState = useSpokenStore.getState().isPlaying ? 'playing' : 'paused'
      updateBookPositionState()
    }

    function refreshView() {
      const next = playedPartyItem() ?? watchedVideo() ?? openBook()
      if (next?.key === view?.key) return
      view = next
      if (next === null) {
        showPersonal(false)
        return
      }
      // The player's transport and seek handlers reach the party, which takes their intents.
      sourceRef.current = 'player'
      updateHandlerSet('player')
      setViewMetadata(next, viewArtwork(next))
      if (next.spoken) showBookPlayback()
      else showVideoPlayback(next)
    }

    const unsubParty = usePartyStore.subscribe(refreshView)
    const unsubHold = subscribePartyPlaybackHold(refreshView)
    const unsubRadioView = useRadioStore.subscribe(refreshView)
    const unsubVideo = useVideoPresentation.subscribe((state, prevState) => {
      refreshView()
      if (!view?.video || state.party !== view.partyId) return
      if (state.state !== prevState.state || state.party !== prevState.party) {
        ms.playbackState = state.state === 'playing' ? 'playing' : 'paused'
      }
      if (shownVideoPosition(state) !== shownVideoPosition(prevState) || state.duration !== prevState.duration) {
        updateVideoPositionState(state)
      }
    })

    const unsubBook = useSpokenStore.subscribe(() => {
      refreshView()
      if (view?.spoken) showBookPlayback()
    })
    const unsubBookTime = spokenTime.subscribe(() => {
      refreshView()
      if (view?.spoken) updateBookPositionState()
    })

    // --- Initialize from current state on mount ---
    showPersonal(true)
    refreshView()

    return () => {
      unsubPlayer()
      unsubRadio()
      unsubTime()
      unsubParty()
      unsubHold()
      unsubRadioView()
      unsubVideo()
      unsubBook()
      unsubBookTime()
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
