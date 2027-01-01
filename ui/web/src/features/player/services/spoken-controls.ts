import { toast } from 'sonner'
import { subscribePartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { playbackClock } from '@/features/session/services/playback-clock'
import {
  announceListenerAction,
  onListenerAction,
  requestPlayback,
  sendPlaybackIntent,
  type PlaybackIntent,
} from '@/features/session/services/playback-execution'
import {
  chapterAt,
  kindOf,
  nextChapterStart,
  previousChapterStart,
  timeAfterPause,
  type SpokenKind,
} from '@/features/session/services/spoken-item'
import type { PlaybackMediaResource, SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { createLogger } from '@/shared/lib/logger'
import { capturePrincipal, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { leftPosition } from '../stores/left-song'
import { usePlayerStore } from '../stores/player-store'
import { getCurrentTime, spokenTime } from '../stores/player-time-tracker'
import { useSpokenStore, type SleepChoice } from '../stores/spoken-store'
import { audiobookPositions } from './audiobook-positions'
import { awaitEpisodeFile, EpisodeFileError } from './episode-files'
import { episodePositions } from './episode-positions'
import type { ListeningPositions, ListeningState } from './listening-positions'

const logger = createLogger('SpokenControls')

/** What the two skip buttons and a headset move by. */
export const SECONDS_BACK = 15
export const SECONDS_AHEAD = 30

/** After a shorter pause play goes on at once, without a look at what other apps have reported. */
const SHORT_PAUSE_MS = 60_000

/** The player's own report is dated about when it stopped. It is no listening elsewhere. */
const SAME_MOMENT_MS = 1_000

const KEPT: Record<SpokenKind, ListeningPositions> = { book: audiobookPositions, episode: episodePositions }

let provided: ListeningPositions | null = null

export function listeningPositions(kind: SpokenKind): ListeningPositions {
  return provided ?? KEPT[kind]
}

export function provideListeningPositions(next: ListeningPositions): () => void {
  provided = next
  return () => {
    if (provided === next) provided = null
  }
}

const spokenMedia = (publicId: string): PlaybackMediaResource => ({ kind: 'spoken', publicId })
const now = () => playbackClock.read().milliseconds

function notify(error: unknown): void {
  toast.error('Playback request failed', {
    description: error instanceof Error ? error.message : 'The playback connection is unavailable.',
  })
}

const submit = (intent: PlaybackIntent) => requestPlayback(intent).catch(notify)

/** An episode can be on its way for minutes, and the second press of a double one must not end that unnoticed. */
const DOUBLE_PRESS_MS = 500

interface Start {
  isSent: boolean
  kind: SpokenKind
  pressedAt: number
  end: () => void
}

/** The start or resume that is under way. */
let start: Start | null = null

/** The start that failed because the server could not get the file. It can be tried again until something else plays. */
let failed: { again: () => Promise<void>; forget: () => void } | null = null

/** Tells once the listener has signed out, or somebody else has signed in. */
function onSignOut(listener: () => void): () => void {
  const listening = capturePrincipal()

  return subscribeOwnership(() => { if (!isCurrentOwnership(listening)) listener() })
}

function closeFailure(): void {
  if (failed === null) return
  const { forget } = failed
  failed = null
  forget()
  useSpokenStore.getState().showWait(null)
}

function showFailure({ message }: EpisodeFileError, again: () => Promise<void>): void {
  const stopWatching = [
    onListenerAction((action) => { if (action === 'load' || action === 'play') closeFailure() }),
    onSignOut(closeFailure),
  ]
  failed = { again, forget: () => stopWatching.forEach(stop => stop()) }
  useSpokenStore.getState().showWait({ state: 'failed', message })
}

interface Beginning {
  itemId: string
  kind: SpokenKind
  /** What to ask the session for. The signal aborts when the start ends before that. */
  intent: (signal: AbortSignal) => Promise<PlaybackIntent>
  /** The same start once more. */
  again: () => Promise<void>
}

/**
 * Starts an item, or goes on with it, once the server has told where. Whatever the listener does
 * before the answer is there ends the start. Afterwards a seek follows it, and everything else ends it.
 * Tells whether the start was carried out.
 */
async function begin({ itemId, kind, intent: ask, again }: Beginning): Promise<boolean> {
  // Ends the start before this one.
  announceListenerAction('play')
  const { markStarting, showWait } = useSpokenStore.getState()
  const ended = new AbortController()
  const own: Start = {
    isSent: false,
    kind,
    pressedAt: performance.now(),
    end: () => {
      if (start !== own) return
      start = null
      ended.abort()
      markStarting(null)
      showWait(null)
    },
  }
  const stopWatching = [
    onListenerAction((action) => { if (action !== 'seek' || !own.isSent) own.end() }),
    subscribePartyPlaybackHold(own.end),
    onSignOut(own.end),
  ]
  start = own
  markStarting(itemId)
  try {
    const intent = await ask(ended.signal)
    if (start !== own) return false
    own.isSent = true
    await sendPlaybackIntent(intent)

    return true
  } catch (error) {
    if (start !== own) return false
    own.end()
    if (error instanceof EpisodeFileError) showFailure(error, again)
    else notify(error)

    return false
  } finally {
    stopWatching.forEach(stop => stop())
    own.end()
  }
}

/** Has the server get the file that an episode may lack, and tells the listener while that takes time. */
async function haveFile(itemId: string, kind: SpokenKind, signal: AbortSignal): Promise<void> {
  if (kind !== 'episode') return
  const { showWait } = useSpokenStore.getState()
  let hasWaited = false
  await awaitEpisodeFile(itemId, signal, (percent) => {
    hasWaited = true
    showWait({ state: 'getting', percent })
  })
  if (hasWaited) showWait({ state: 'here' })
}

/** Ends the start that is under way. One that was sent is followed by a pause. */
async function endStart(): Promise<void> {
  if (start?.kind === 'episode' && performance.now() - start.pressedAt < DOUBLE_PRESS_MS) return
  if (start?.isSent) await submit({ action: 'pause' })
  else announceListenerAction('pause')
}

/** For play that began on another device, which a file that arrives later must not take away. */
export function endUnsentStart(): void {
  if (start?.isSent === false) start.end()
}

/** Play goes on at the place that the listener chose, also when no device has heard it. */
const choosePlace = (itemId: string) => useSpokenStore.getState().choosePlace(itemId, now())

/** The sleep timer waits for the end of the chapter that play was moved to, once it is there. */
function renewSleep(itemId: string, time: number): void {
  const { item, renewSleep: renew } = useSpokenStore.getState()
  if (item?.publicId === itemId) renew(chapterAt(item, time).end)
}

/** Where a member stopped, moved back by the length of the pause. */
function resumeTime({ position, updatedAt }: ListeningState): number {
  if (position === null) return 0
  const time = position.timeMs / 1000

  return updatedAt === null ? time : timeAfterPause(time, now() - Date.parse(updatedAt))
}

/**
 * Plays a book or an episode: at a time in it, or where the member stopped. Play from the beginning
 * would overwrite a position that the server could not tell, so nothing plays then.
 */
export async function playSpokenItem(itemId: string, time?: number, kind: SpokenKind = 'book'): Promise<void> {
  const positions = listeningPositions(kind)
  const isCarriedOut = await begin({
    itemId,
    kind,
    intent: async (signal) => {
      // Before the place, which another device can move while the file is on its way.
      await haveFile(itemId, kind, signal)
      const [kept, defaultSpeed] = await Promise.all([positions.state(itemId), positions.defaultSpeed()])

      return {
        action: 'load',
        media: spokenMedia(itemId),
        position: time ?? resumeTime(kept),
        rate: kept.speed ?? defaultSpeed,
        desiredState: 'playing',
      }
    },
    again: () => playSpokenItem(itemId, time, kind),
  })
  if (!isCarriedOut || time === undefined) return
  choosePlace(itemId)
  renewSleep(itemId, time)
}

/** Where the seek goes that is under way: the next step counts from there. */
let target: number | null = null

export const shownTime = () => target ?? spokenTime.current()

function withItem(action: (item: SpokenItemResource) => void): void {
  const { item } = useSpokenStore.getState()
  if (item !== null) action(item)
}

function seek(time: number): void {
  withItem((item) => {
    const position = Math.min(Math.max(0, time), item.duration)
    target = position
    choosePlace(item.publicId)
    requestPlayback({ action: 'seek', position }).then(() => renewSleep(item.publicId, position), notify).finally(() => {
      if (target === position) target = null
    })
  })
}

/** When the item was last heard or moved as far as this tab knows, or null. */
function placeKnownAt({ publicId }: SpokenItemResource): number | null {
  const { heardAt, chosen } = useSpokenStore.getState()
  const times = [heardAt, chosen?.itemId === publicId ? chosen.at : null].filter(at => at !== null)

  return times.length > 0 ? Math.max(...times) : null
}

/** Goes on where the newest listening was, here or in another app, and back a little after a pause. */
async function resume(item: SpokenItemResource): Promise<void> {
  const { publicId } = item
  const kind = kindOf(item)
  const knownAt = placeKnownAt(item)
  const time = shownTime()
  const hasEnded = time >= item.duration
  const isShortPause = knownAt !== null && now() - knownAt < SHORT_PAUSE_MS
  await begin({
    itemId: publicId,
    kind,
    intent: async (signal) => {
      if (isShortPause) return { action: 'play' }
      await haveFile(publicId, kind, signal)
      if (hasEnded) return { action: 'play' }
      const kept = await listeningPositions(kind).state(publicId).catch((error: unknown) => {
        logger.warn('The listening position could not be read:', error)
        return null
      })
      const keptAt = kept?.updatedAt ? Date.parse(kept.updatedAt) : null
      const isKeptNewer = kept !== null && keptAt !== null && (knownAt === null || keptAt > knownAt + SAME_MOMENT_MS)
      const from = isKeptNewer ? resumeTime(kept) : knownAt === null ? time : timeAfterPause(time, now() - knownAt)

      return from === time
        ? { action: 'play' }
        : { action: 'load', media: spokenMedia(publicId), position: from, desiredState: 'playing' }
    },
    again: () => resume(item),
  })
}

/** The speeds to save, by item. */
const unsaved = new Map<string, number>()

/** Saves one speed after the other, and of those that wait only the newest: the server keeps the one that comes last. */
async function saveSpeed(item: SpokenItemResource, rate: number): Promise<void> {
  const { publicId } = item
  const isSaving = unsaved.has(publicId)
  unsaved.set(publicId, rate)
  if (isSaving) return
  let saved: number | undefined
  while (unsaved.get(publicId) !== saved) {
    saved = unsaved.get(publicId)!
    await listeningPositions(kindOf(item)).saveSpeed(publicId, saved).catch((error: unknown) => {
      logger.warn('The speed could not be saved:', error)
    })
  }
  unsaved.delete(publicId)
}

export const spokenControls = {
  setPlaying: async (playing: boolean): Promise<void> => {
    const { item, isPlaying } = useSpokenStore.getState()
    if (item === null) return
    if (playing) await resume(item)
    else if (start !== null && !isPlaying) await endStart()
    else await submit({ action: 'pause' })
  },
  endStart,
  /** Starts the episode again whose file did not come. */
  tryAgain: async (): Promise<void> => failed?.again(),
  closeFailure,
  seek,
  skip: (seconds: number) => seek(shownTime() + seconds),
  previousChapter: () => withItem(item => seek(previousChapterStart(item, shownTime()))),
  nextChapter: () => withItem((item) => {
    const start = nextChapterStart(item, shownTime())
    if (start !== null) seek(start)
  }),
  playChapter: (index: number) => withItem((item) => {
    const { start } = chapterAt(item, item.chapters[index].start)
    if (useSpokenStore.getState().isPlaying) {
      seek(start)
      return
    }
    choosePlace(item.publicId)
    requestPlayback({ action: 'load', media: spokenMedia(item.publicId), position: start, desiredState: 'playing' })
      .then(() => renewSleep(item.publicId, start), notify)
  }),
  setRate: (requested: number) => withItem((item) => {
    const rate = Math.round(requested * 20) / 20
    const { requestRate } = useSpokenStore.getState()
    requestRate(rate)
    requestPlayback({ action: 'rate', rate })
      .then(() => saveSpeed(item, rate), notify)
      .finally(() => {
        if (useSpokenStore.getState().requestedRate === rate) requestRate(null)
      })
  }),
  setSleep,
}

/** Stops play after so many minutes, or lets the player stop at the end of the chapter. */
function setSleep(choice: SleepChoice | null): void {
  const { setSleep: keep } = useSpokenStore.getState()
  if (choice === null) {
    keep(null)
  } else if (choice === 'chapter') {
    withItem(item => keep({ choice, endsAt: null, chapterEnd: chapterAt(item, shownTime()).end }))
  } else {
    const milliseconds = choice * 60_000
    const sleep = { choice, endsAt: Date.now() + milliseconds, chapterEnd: null }
    keep(sleep)
    setTimeout(() => {
      if (useSpokenStore.getState().sleep === sleep) fallAsleep()
    }, milliseconds)
  }
}

export function fallAsleep(): void {
  useSpokenStore.getState().setSleep(null)
  submit({ action: 'pause' })
}

/** Closes the book and shows the queue of songs, paused at the song that it was left at. */
export async function backToMusic(): Promise<void> {
  const { currentTrack, leftSong } = usePlayerStore.getState()
  if (currentTrack === null || useSpokenStore.getState().item === null) return
  await submit({
    action: 'load',
    media: { kind: 'song', publicId: currentTrack.publicId },
    position: leftSong === null ? getCurrentTime() : leftPosition(leftSong, currentTrack),
    desiredState: 'paused',
  })
}
