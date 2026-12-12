import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { beginChangeWait, attachWaitPicture, joinWait } from '../../hooks/playback-waiting'
import { useVideoPresentation } from '../video-presentation-store'

describe('video presentation errors', () => {
  beforeEach(() => {
    useVideoPresentation.getState().select('')
  })

  it('dismisses the shown error only while it is still the named message', () => {
    const store = useVideoPresentation.getState()
    store.reportError(new Error('Previous playback is unconfirmed.'))

    store.dismissError('Another message')
    expect(useVideoPresentation.getState().error).toBe(
      'Previous playback is unconfirmed.'
    )

    store.dismissError('Previous playback is unconfirmed.')
    expect(useVideoPresentation.getState().error).toBeNull()
  })

  it('does not notify subscribers when there is nothing to dismiss', () => {
    let notifications = 0
    const unsubscribe = useVideoPresentation.subscribe(() => {
      notifications += 1
    })

    useVideoPresentation
      .getState()
      .dismissError('Previous playback is unconfirmed.')

    unsubscribe()
    expect(notifications).toBe(0)
  })

  it('retains independent timing preferences for the same movie and resets them for another movie', () => {
    const store = useVideoPresentation.getState()
    store.select('video-1')
    store.publish({
      subtitleOffsetMs: 600,
      audioOffsetMs: -300,
      quality: '720p'
    })
    store.select('video-1')
    expect(useVideoPresentation.getState()).toMatchObject({
      subtitleOffsetMs: 600,
      audioOffsetMs: -300,
      quality: '720p'
    })
    store.select('video-2')
    expect(useVideoPresentation.getState()).toMatchObject({
      subtitleOffsetMs: 0,
      audioOffsetMs: 0,
      quality: 'auto'
    })
  })
})

describe('video presentation waiting', () => {
  beforeEach(() => {
    useVideoPresentation.getState().select('')
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  const store = () => useVideoPresentation.getState()

  it('shows a skip at once and moves it from its previous target for every further step', () => {
    store().select('video-1')
    store().publish({ currentTime: 600 })

    for (const at of [1000, 1100, 1200]) {
      const { waiting, currentTime } = store()
      store().beginWaiting('skip', (waiting?.target ?? currentTime) + 10, at)
    }

    expect(store().waiting).toMatchObject({
      cause: 'skip',
      target: 630,
      startedAt: 1000,
      stage: null,
      joined: false
    })
  })

  it('keeps the start a Play began while the player opens its video', () => {
    store().select('video-1')
    store().beginWaiting('start', 1200, 1000)
    const started = store().waiting

    store().select('video-2')

    expect(store().waiting).toBe(started)
  })

  it('drops the wait and releases its picture when the presentation closes', () => {
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    store().select('video-1')
    store().updateWaiting((current) => {
      const change = beginChangeWait(current, 'quality', 455, 1000)
      return attachWaitPicture(change, change.request, 'blob:frame')
    })

    store().select('')

    expect(store().waiting).toBeNull()
    expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:frame')
  })

  it('releases a captured frame that the next wait does not hold', () => {
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    store().updateWaiting((current) => {
      const change = beginChangeWait(current, 'quality', 455, 1000)
      return attachWaitPicture(change, change.request, 'blob:frame')
    })

    store().beginWaiting('skip', 610, 1100)

    expect(store().waiting?.picture).toBeNull()
    expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:frame')
  })

  it('drops an input wait whose request failed before it reached the player', () => {
    store().beginWaiting('skip', 610, 1000)

    store().reportError(new Error('The seek was refused.'))

    expect(store().waiting).toBeNull()
    expect(store().error).toBe('The seek was refused.')
  })

  it('keeps a wait the player holds when an unrelated request fails', () => {
    store().beginWaiting('skip', 610, 1000)
    store().updateWaiting((current) => joinWait(current, 'skip', 610, 1100))
    const held = store().waiting

    store().reportError(new Error('Fullscreen is unavailable in this browser.'))

    expect(store().waiting).toBe(held)
  })

  it('replaces the wait with the player error in one update', () => {
    store().beginWaiting('skip', 610, 1000)
    store().updateWaiting((current) => joinWait(current, 'skip', 610, 1100))
    const seen: Array<{ waiting: boolean; error: string | null }> = []
    const unsubscribe = useVideoPresentation.subscribe((state) => {
      seen.push({ waiting: state.waiting !== null, error: state.error })
    })

    store().publish({ state: 'error', error: 'The video could not be converted for playback.' })
    store().publish({ state: 'error', error: 'The video could not be converted for playback.', currentTime: 12 })

    unsubscribe()
    expect(seen).toEqual([
      { waiting: false, error: 'The video could not be converted for playback.' },
      { waiting: false, error: 'The video could not be converted for playback.' }
    ])
  })
})
