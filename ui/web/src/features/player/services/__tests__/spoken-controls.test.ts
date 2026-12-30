import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { toast } from 'sonner'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { spokenItem, spokenItemWithChapters } from '@/features/session/__tests__/spoken-item-fixture'
import { registerPlaybackIntentHandler, requestPlayback, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { pausePlaybackForRadio } from '@/features/session/services/playback-session-coordinator'
import { capturePrincipal } from '@/shared/live/ownership'
import { usePlayerStore, type Track } from '../../stores/player-store'
import { spokenTime, updateTime } from '../../stores/player-time-tracker'
import { isToPlay, shownRate, useSpokenStore } from '../../stores/spoken-store'
import type { ListeningPositions, ListeningState } from '../listening-positions'
import { backToMusic, playSpokenItem, provideListeningPositions, spokenControls } from '../spoken-controls'

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))

const NOW = new Date('2026-12-30T08:00:00Z')
const book = spokenItemWithChapters([600, 600, 600])
const media = { kind: 'spoken' as const, publicId: book.publicId }

const untouched: ListeningState = { position: null, finishedAt: null, speed: null, updatedAt: null }
const ago = (milliseconds: number) => new Date(NOW.getTime() - milliseconds).toISOString()

let intents: PlaybackIntent[]
let answer: () => Promise<void>
let kept: ListeningState
let positions: ListeningPositions
let cleanup: (() => void)[]

beforeEach(() => {
  vi.useFakeTimers({ now: NOW })
  vi.mocked(toast.error).mockReset()
  intents = []
  answer = async () => undefined
  kept = untouched
  positions = {
    state: vi.fn(async () => kept),
    defaultSpeed: vi.fn(async () => 1.25),
    report: vi.fn(async () => undefined),
    reportPath: () => '/position',
    saveSpeed: vi.fn(async () => undefined),
  }
  cleanup = [
    provideListeningPositions(positions),
    registerPlaybackIntentHandler((intent) => {
      intents.push(intent)
      return answer()
    }),
  ]
  useSpokenStore.getState().close()
  useSpokenStore.setState({ chosen: null })
  spokenTime.update(0)
})

afterEach(() => {
  cleanup.forEach(stop => stop())
  vi.useRealTimers()
})

/** The session holds the book at a time, last heard so long ago. */
function show(time: number, heardMsAgo: number | null = 0, isPlaying = false): void {
  useSpokenStore.getState().show(book)
  useSpokenStore.getState().observe({ isPlaying, heardAt: heardMsAgo === null ? null : NOW.getTime() - heardMsAgo })
  spokenTime.update(time)
}

describe('playing a book from its page', () => {
  it('opens a new one at its beginning, at the member\'s default speed', async () => {
    await playSpokenItem(book.publicId)

    expect(intents).toEqual([{ action: 'load', media, position: 0, rate: 1.25, desiredState: 'playing' }])
  })

  it('continues where the member stopped, at the speed of the book', async () => {
    kept = { ...untouched, position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 }, speed: 1.5, updatedAt: ago(30_000) }
    await playSpokenItem(book.publicId)

    expect(intents).toEqual([{ action: 'load', media, position: 700, rate: 1.5, desiredState: 'playing' }])
  })

  it('goes back 10 seconds after a pause of two hours', async () => {
    kept = { ...untouched, position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 }, updatedAt: ago(2 * 3_600_000) }
    await playSpokenItem(book.publicId)

    expect(intents[0]).toMatchObject({ position: 690 })
  })

  it('begins a finished one again', async () => {
    kept = { ...untouched, finishedAt: ago(3_600_000), updatedAt: ago(3_600_000) }
    await playSpokenItem(book.publicId)

    expect(intents[0]).toMatchObject({ position: 0 })
  })

  it('opens it at the time of a chapter without going back', async () => {
    kept = { ...untouched, position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 }, updatedAt: ago(2 * 3_600_000) }
    await playSpokenItem(book.publicId, 1200)

    expect(intents[0]).toMatchObject({ position: 1200 })
  })

  it('plays nothing without the position, which play from the beginning would overwrite', async () => {
    vi.mocked(positions.state).mockRejectedValue(new Error('offline'))
    await playSpokenItem(book.publicId)

    expect(intents).toEqual([])
    expect(toast.error).toHaveBeenCalledOnce()
  })
})

describe('play and pause', () => {
  it('go on at once after a short pause', async () => {
    show(700, 30_000)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'play' }])
    expect(positions.state).not.toHaveBeenCalled()
  })

  it.each([
    [60_000, 697],
    [2 * 3_600_000, 690],
    [2 * 86_400_000, 680],
  ])('go back a little after %d ms', async (pausedMs, position) => {
    show(700, pausedMs)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'load', media, position, desiredState: 'playing' }])
  })

  it('take the place that another app has reached since', async () => {
    kept = { ...untouched, position: { file: 'part3', offsetMs: 0, timeMs: 1_200_000 }, updatedAt: ago(90_000) }
    show(700, 2 * 3_600_000)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'load', media, position: 1197, desiredState: 'playing' }])
  })

  it('know the length of the pause from the server after the page was loaded again', async () => {
    kept = { ...untouched, position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 }, updatedAt: ago(3 * 3_600_000) }
    show(700, null)
    await spokenControls.setPlaying(true)

    expect(intents[0]).toMatchObject({ position: 690 })
  })

  it('go on where the session stands when the server does not tell', async () => {
    vi.mocked(positions.state).mockRejectedValue(new Error('offline'))
    show(700, null)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'play' }])
  })

  it('go on in the last minute where this device stopped, although its own report finished the book', async () => {
    kept = { ...untouched, finishedAt: ago(3_600_000), updatedAt: ago(3_600_000) }
    show(1760, 3_600_000)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'load', media, position: 1750, desiredState: 'playing' }])
  })

  it('go on where the listener moved the book since the page was opened, whatever the server kept', async () => {
    kept = { ...untouched, position: { file: 'part1', offsetMs: 100_000, timeMs: 100_000 }, updatedAt: ago(60_000) }
    show(100, null)
    spokenControls.nextChapter()
    await vi.advanceTimersByTimeAsync(0)
    spokenTime.update(600)
    await spokenControls.setPlaying(true)
    expect(intents).toEqual([{ action: 'seek', position: 600 }, { action: 'play' }])

    await vi.advanceTimersByTimeAsync(2 * 60_000)
    await spokenControls.setPlaying(true)
    expect(intents.at(-1)).toMatchObject({ action: 'load', position: 597 })
  })

  it('go on at a chapter that was chosen, and paused before it was heard', async () => {
    kept = { ...untouched, position: { file: 'part1', offsetMs: 100_000, timeMs: 100_000 }, updatedAt: ago(10 * 60_000) }
    show(100, 10 * 60_000)
    spokenControls.playChapter(2)
    spokenTime.update(1200)
    await spokenControls.setPlaying(false)
    await spokenControls.setPlaying(true)
    expect(intents.at(-1)).toEqual({ action: 'play' })

    await vi.advanceTimersByTimeAsync(10 * 60_000)
    await spokenControls.setPlaying(true)
    expect(intents.at(-1)).toMatchObject({ action: 'load', position: 1197 })
  })

  it('begin a book again that was marked as finished since, and one that has ended', async () => {
    kept = { ...untouched, finishedAt: ago(600_000), updatedAt: ago(600_000) }
    show(1760, 3_600_000)
    await spokenControls.setPlaying(true)
    show(1800, 3_600_000)
    await spokenControls.setPlaying(true)

    expect(intents).toEqual([{ action: 'load', media, position: 0, desiredState: 'playing' }, { action: 'play' }])
  })

  it('pause the session', async () => {
    show(700, 0, true)
    await spokenControls.setPlaying(false)

    expect(intents).toEqual([{ action: 'pause' }])
  })
})

describe('a start that waits for the server', () => {
  const later = 1_500
  const isStarting = () => useSpokenStore.getState().startingId

  beforeEach(() => {
    kept = { ...untouched, position: { file: 'part2', offsetMs: 100_000, timeMs: 700_000 }, updatedAt: ago(2 * 3_600_000) }
    vi.mocked(positions.state).mockImplementation(() => new Promise(resolve => { setTimeout(() => resolve(kept), later) }))
  })

  const waits = async (action: () => unknown) => {
    await vi.advanceTimersByTimeAsync(100)
    action()
    await vi.advanceTimersByTimeAsync(later)
    expect(isStarting()).toBeNull()
  }

  it('is shown until it plays, and plays once', async () => {
    playSpokenItem(book.publicId)
    expect(isStarting()).toBe(book.publicId)
    await vi.advanceTimersByTimeAsync(later)

    expect(intents).toMatchObject([{ action: 'load', position: 690 }])
    expect(isStarting()).toBeNull()
  })

  it('ends when another item is started', async () => {
    playSpokenItem(book.publicId)
    await waits(() => { playSpokenItem('another') })

    expect(intents).toMatchObject([{ action: 'load', media: { publicId: 'another' } }])
  })

  it.each<[string, () => unknown]>([
    ['a second press', () => spokenControls.endStart()],
    ['a station', () => pausePlaybackForRadio()],
    ['a party', () => { setPartyPlaybackHold({ partyId: 'party', takes: 'song' }) }],
  ])('ends without a word with %s', async (_, action) => {
    playSpokenItem(book.publicId)
    await waits(action)
    setPartyPlaybackHold(null)

    expect(intents).toEqual([])
    expect(toast.error).not.toHaveBeenCalled()
  })

  it.each<[string, PlaybackIntent]>([
    ['a song', { action: 'load', media: { kind: 'song', publicId: 'song' } }],
    ['a film', { action: 'load', media: { kind: 'video', publicId: 'film' } }],
    ['the next song', { action: 'next' }],
    ['Play of what is open', { action: 'play' }],
  ])('leaves the word to %s', async (_, intent) => {
    playSpokenItem(book.publicId)
    await waits(() => requestPlayback(intent))

    expect(intents).toEqual([intent])
  })

  it('goes on while the listener changes the volume, the speed or the queue', async () => {
    playSpokenItem(book.publicId)
    await waits(() => Promise.all([
      requestPlayback({ action: 'volume', volume: 0.5 }),
      requestPlayback({ action: 'queue', queue: ['song'], currentTrackIndex: 0 }),
    ]))

    expect(intents.at(-1)).toMatchObject({ action: 'load', media })
  })

  it('ends as a resume with Pause, before anything was sent', async () => {
    show(700, 2 * 3_600_000)
    spokenControls.setPlaying(true)
    expect(isToPlay(useSpokenStore.getState())).toBe(true)
    await waits(() => spokenControls.setPlaying(false))

    expect(intents).toEqual([])
  })

  it('ends as a resume with the next chapter, which it does not take back', async () => {
    show(100, 2 * 3_600_000)
    spokenControls.setPlaying(true)
    await waits(() => spokenControls.nextChapter())

    expect(intents).toEqual([{ action: 'seek', position: 600 }])
  })

  it('is followed by a pause once it was sent, and by a seek without an end', async () => {
    answer = () => new Promise<void>((resolve) => { setTimeout(resolve, 1_000) })
    playSpokenItem(book.publicId)
    await vi.advanceTimersByTimeAsync(later)
    show(690)
    spokenControls.skip(30)
    expect(isStarting()).toBe(book.publicId)

    spokenControls.endStart()
    expect(isStarting()).toBeNull()
    expect(intents.map(({ action }) => action)).toEqual(['load', 'seek', 'pause'])
    await vi.advanceTimersByTimeAsync(1_000)
  })
})

describe('moving in the book', () => {
  it('skips from where the last skip goes, not from the time that is still shown', () => {
    show(100)
    spokenControls.skip(30)
    spokenControls.skip(30)
    spokenControls.skip(-15)

    expect(intents).toEqual([130, 160, 145].map(position => ({ action: 'seek', position })))
  })

  it('stays inside the book', () => {
    show(10)
    spokenControls.skip(-15)
    expect(intents.at(-1)).toEqual({ action: 'seek', position: 0 })

    show(1790)
    spokenControls.seek(5000)
    expect(intents.at(-1)).toEqual({ action: 'seek', position: 1800 })
  })

  it('goes to the chapters around, and not past the last one', async () => {
    show(700)
    spokenControls.nextChapter()
    await vi.advanceTimersByTimeAsync(0)
    spokenControls.previousChapter()
    await vi.advanceTimersByTimeAsync(0)
    expect(intents).toEqual([1200, 600].map(position => ({ action: 'seek', position })))

    show(1300)
    spokenControls.nextChapter()
    expect(intents).toHaveLength(2)
  })

  it('plays a chapter that is chosen from the list, also from a pause', async () => {
    show(100, 0, true)
    spokenControls.playChapter(2)
    show(100, 0, false)
    spokenControls.playChapter(1)

    expect(intents).toEqual([
      { action: 'seek', position: 1200 },
      { action: 'load', media, position: 600, desiredState: 'playing' },
    ])
  })
})

describe('the speed', () => {
  it('is asked for in steps, shown at once and kept for the book', async () => {
    show(100)
    let settle = () => undefined as void
    answer = () => new Promise<void>((resolve) => { settle = resolve })
    spokenControls.setRate(1.5000000002)

    expect(shownRate(useSpokenStore.getState())).toBe(1.5)
    expect(intents).toEqual([{ action: 'rate', rate: 1.5 }])
    settle()
    await vi.advanceTimersByTimeAsync(0)
    expect(positions.saveSpeed).toHaveBeenCalledExactlyOnceWith(book.publicId, 1.5)
  })

  it('is saved one after the other, and only the newest of those that wait', async () => {
    show(100)
    const saved: (() => void)[] = []
    vi.mocked(positions.saveSpeed).mockImplementation(() => new Promise<void>(resolve => { saved.push(resolve) }))
    for (const rate of [1.05, 1.1, 1.15]) spokenControls.setRate(rate)
    await vi.advanceTimersByTimeAsync(0)
    expect(positions.saveSpeed).toHaveBeenCalledExactlyOnceWith(book.publicId, 1.05)

    saved.splice(0).forEach(done => done())
    await vi.advanceTimersByTimeAsync(0)
    expect(vi.mocked(positions.saveSpeed).mock.calls.map(([, rate]) => rate)).toEqual([1.05, 1.15])
    saved.splice(0).forEach(done => done())
    await vi.advanceTimersByTimeAsync(0)
    spokenControls.setRate(2)
    await vi.advanceTimersByTimeAsync(0)
    expect(positions.saveSpeed).toHaveBeenLastCalledWith(book.publicId, 2)
    saved.splice(0).forEach(done => done())
    await vi.advanceTimersByTimeAsync(0)
  })

  it('is the old one again when the device refuses it', async () => {
    show(100)
    answer = () => Promise.reject(new Error('The destination rejected the playback request.'))
    spokenControls.setRate(2)
    await vi.advanceTimersByTimeAsync(0)

    expect(shownRate(useSpokenStore.getState())).toBe(1)
    expect(positions.saveSpeed).not.toHaveBeenCalled()
    expect(toast.error).toHaveBeenCalledOnce()
  })
})

describe('the sleep timer', () => {
  it('pauses after its minutes', async () => {
    show(100, 0, true)
    spokenControls.setSleep(15)
    await vi.advanceTimersByTimeAsync(15 * 60_000 - 1)
    expect(intents).toEqual([])

    await vi.advanceTimersByTimeAsync(1)
    expect(intents).toEqual([{ action: 'pause' }])
    expect(useSpokenStore.getState().sleep).toBeNull()
  })

  it('counts from the last choice, and not at all once it is off', async () => {
    show(100, 0, true)
    spokenControls.setSleep(15)
    await vi.advanceTimersByTimeAsync(10 * 60_000)
    spokenControls.setSleep(30)
    await vi.advanceTimersByTimeAsync(10 * 60_000)
    expect(intents).toEqual([])

    spokenControls.setSleep(null)
    await vi.advanceTimersByTimeAsync(3_600_000)
    expect(intents).toEqual([])
  })

  it('waits for the end of the chapter that it was set in, and of the one that a seek goes to once it is there', async () => {
    let settle = () => undefined as void
    answer = () => new Promise<void>((resolve) => { settle = resolve })
    show(700, 0, true)
    spokenControls.setSleep('chapter')
    const chapterEnd = () => useSpokenStore.getState().sleep?.chapterEnd
    expect(chapterEnd()).toBe(1200)

    spokenControls.seek(100)
    expect(chapterEnd()).toBe(1200)
    settle()
    await vi.advanceTimersByTimeAsync(0)
    expect(chapterEnd()).toBe(600)
  })

  it('ends with the book', async () => {
    show(100, 0, true)
    spokenControls.setSleep(15)
    useSpokenStore.getState().close()
    await vi.advanceTimersByTimeAsync(3_600_000)

    expect(intents).toEqual([])
  })
})

describe('going back to the music', () => {
  it('does nothing when no book is open', async () => {
    usePlayerStore.setState({ queue: tracks, currentIndex: 4, currentTrack: tracks[4], leftSong: null })
    await backToMusic()

    expect(intents).toEqual([])
  })

  const tracks: Track[] = ['one', 'two', 'three', 'four', 'five', 'six'].map(id => ({ publicId: id, title: id, available: true }))

  it('shows the queue at its fifth song, paused where it was left', async () => {
    usePlayerStore.setState({
      queue: tracks,
      currentIndex: 4,
      currentTrack: tracks[4],
      leftSong: { publicId: 'five', position: 42, owner: capturePrincipal() },
    })
    updateTime(0)
    show(100, 0, true)
    await backToMusic()

    expect(intents).toEqual([{ action: 'load', media: { kind: 'song', publicId: 'five' }, position: 42, desiredState: 'paused' }])
  })

  it('has nowhere to go without a song', async () => {
    usePlayerStore.setState({ queue: [], currentIndex: -1, currentTrack: null })
    show(100)
    await backToMusic()

    expect(intents).toEqual([])
  })
})

it('keeps no chapters of an item that has none', () => {
  useSpokenStore.getState().show(spokenItem([600]))
  spokenTime.update(300)
  spokenControls.nextChapter()
  spokenControls.previousChapter()

  expect(intents).toEqual([{ action: 'seek', position: 0 }])
})
