import { toast } from 'sonner'
import { playbackClock } from '@/features/session/services/playback-clock'
import { requestPlayback } from '@/features/session/services/playback-execution'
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
import { leftPosition } from '../stores/left-song'
import { usePlayerStore } from '../stores/player-store'
import { getCurrentTime, spokenTime } from '../stores/player-time-tracker'
import { useSpokenStore, type SleepChoice } from '../stores/spoken-store'
import { audiobookPositions } from './audiobook-positions'
import { episodePositions } from './episode-positions'
import type { ListeningPositions, ListeningState } from './listening-positions'

const logger = createLogger('SpokenControls')

/** What the two skip buttons and a headset move by. */
export const SECONDS_BACK = 15
export const SECONDS_AHEAD = 30

/** After a shorter pause play goes on at once, without a look at what other apps have reported. */
const SHORT_PAUSE_MS = 60_000

/** The player's own report is dated about when it stopped. The server knows of it whether the item is finished. */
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

const submit = (intent: Parameters<typeof requestPlayback>[0]) => requestPlayback(intent).catch(notify)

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
  try {
    const [kept, defaultSpeed] = await Promise.all([positions.state(itemId), positions.defaultSpeed()])
    await requestPlayback({
      action: 'load',
      media: spokenMedia(itemId),
      position: time ?? resumeTime(kept),
      rate: kept.speed ?? defaultSpeed,
      desiredState: 'playing',
    })
  } catch (error) {
    notify(error)
  }
}

/** Where the seek goes that is under way: the next step counts from there. */
let target: number | null = null

export const shownTime = () => target ?? spokenTime.current()

function withItem(action: (item: SpokenItemResource) => void): void {
  const { item } = useSpokenStore.getState()
  if (item !== null) action(item)
}

function seek(time: number): void {
  withItem(({ duration }) => {
    const position = Math.min(Math.max(0, time), duration)
    target = position
    submit({ action: 'seek', position }).finally(() => {
      if (target === position) target = null
    })
  })
}

/** Goes on where the newest listening was, here or in another app, and back a little after a pause. */
async function resume(item: SpokenItemResource): Promise<void> {
  const { heardAt } = useSpokenStore.getState()
  const time = shownTime()
  const hasEnded = time >= item.duration
  if (hasEnded || (heardAt !== null && now() - heardAt < SHORT_PAUSE_MS)) {
    await submit({ action: 'play' })
    return
  }
  const kept = await listeningPositions(kindOf(item)).state(item.publicId).catch((error: unknown) => {
    logger.warn('The listening position could not be read:', error)
    return null
  })
  const keptAt = kept?.updatedAt ? Date.parse(kept.updatedAt) : null
  const isKeptNewer = kept !== null && keptAt !== null && (heardAt === null || keptAt > heardAt - SAME_MOMENT_MS)
  const from = isKeptNewer ? resumeTime(kept) : heardAt === null ? time : timeAfterPause(time, now() - heardAt)
  await submit(from === time
    ? { action: 'play' }
    : { action: 'load', media: spokenMedia(item.publicId), position: from, desiredState: 'playing' })
}

export const spokenControls = {
  setPlaying: async (playing: boolean): Promise<void> => {
    const { item } = useSpokenStore.getState()
    if (item === null) return
    if (playing) await resume(item)
    else await submit({ action: 'pause' })
  },
  seek,
  skip: (seconds: number) => seek(shownTime() + seconds),
  previousChapter: () => withItem(item => seek(previousChapterStart(item, shownTime()))),
  nextChapter: () => withItem((item) => {
    const start = nextChapterStart(item, shownTime())
    if (start !== null) seek(start)
  }),
  playChapter: (index: number) => withItem((item) => {
    const { start } = chapterAt(item, item.chapters[index].start)
    if (useSpokenStore.getState().isPlaying) seek(start)
    else submit({ action: 'load', media: spokenMedia(item.publicId), position: start, desiredState: 'playing' })
  }),
  setRate: (requested: number) => withItem((item) => {
    const rate = Math.round(requested * 20) / 20
    const { requestRate } = useSpokenStore.getState()
    requestRate(rate)
    requestPlayback({ action: 'rate', rate })
      .then(() => listeningPositions(kindOf(item)).saveSpeed(item.publicId, rate).catch((error: unknown) => {
        logger.warn('The speed could not be saved:', error)
      }), notify)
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
    return
  }
  const sleep = { choice, endsAt: choice === 'chapter' ? null : Date.now() + choice * 60_000 }
  keep(sleep)
  if (sleep.endsAt === null) return
  setTimeout(() => {
    if (useSpokenStore.getState().sleep === sleep) fallAsleep()
  }, sleep.endsAt - Date.now())
}

export function fallAsleep(): void {
  useSpokenStore.getState().setSleep(null)
  submit({ action: 'pause' })
}

/** Closes the book and shows the queue of songs, paused at the song that it was left at. */
export async function backToMusic(): Promise<void> {
  const { currentTrack, leftSong } = usePlayerStore.getState()
  if (currentTrack === null) return
  await submit({
    action: 'load',
    media: { kind: 'song', publicId: currentTrack.publicId },
    position: leftSong === null ? getCurrentTime() : leftPosition(leftSong, currentTrack),
    desiredState: 'paused',
  })
}
