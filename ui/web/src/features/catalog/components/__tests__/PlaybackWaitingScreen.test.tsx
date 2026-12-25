import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, screen } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import type { PlaybackWaiting } from '../../hooks/playback-waiting'
import { PlaybackWaitingScreen } from '../PlaybackWaitingScreen'

vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: (url?: string | null) => ({ src: url ? `blob:${url}` : null, isLoading: false }),
}))

const BACKDROP = '/api/movies/movie/backdrop'

/** Twenty frames, ten seconds apart, five to a row. */
const preview = {
  sprite: { interval: 10, width: 160, height: 90, columns: 5, count: 20 },
  url: 'blob:timeline-preview',
}

function wait(values: Partial<PlaybackWaiting> = {}): PlaybackWaiting {
  return {
    cause: 'skip',
    target: 125,
    stage: null,
    startedAt: performance.now(),
    request: 1,
    joined: true, skipped: false,
    generation: 0,
    picture: null,
    ...values,
  }
}

function plane(container: HTMLElement) {
  return container.firstElementChild as HTMLElement
}

function spinner() {
  return screen.getByRole('status').querySelector('svg')
}

function advance(milliseconds: number) {
  act(() => vi.advanceTimersByTime(milliseconds))
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
})

afterEach(() => {
  cleanup()
  vi.useRealTimers()
})

describe('waiting screen steps', () => {
  it('shows no spinner for a wait that ends within a quarter of a second', () => {
    const view = render(<PlaybackWaitingScreen waiting={wait()} preview={preview} />)

    advance(250)
    expect(spinner()).toBeNull()

    view.unmount()
    advance(1000)
  })

  it('shows the spinner at half a second, the stage line at three and the long-wait line at thirty', () => {
    render(<PlaybackWaitingScreen waiting={wait({ stage: 'awaiting_video_slot' })} preview={preview} />)

    advance(499)
    expect(spinner()).toBeNull()
    advance(1)
    expect(spinner()).not.toBeNull()
    expect(screen.getByRole('status')).toHaveTextContent('')

    advance(2499)
    expect(screen.getByRole('status')).toHaveTextContent('')
    advance(1)
    expect(screen.getByRole('status')).toHaveTextContent('Waiting for a free video slot…')

    advance(27000)
    expect(screen.getByRole('status')).toHaveTextContent('This is taking longer than usual…')
    expect(spinner()).not.toBeNull()
  })

  it('names the target of a skip that has no stage yet', () => {
    render(<PlaybackWaitingScreen waiting={wait({ target: 5025 })} preview={null} />)

    advance(3000)

    expect(screen.getByRole('status')).toHaveTextContent('Preparing the video from 1:23:45…')
  })

  it('shows the right step at once in a tab that returns after forty seconds', () => {
    vi.useRealTimers()
    vi.useFakeTimers({ toFake: ['performance'] })
    render(<PlaybackWaitingScreen waiting={wait()} preview={preview} />)

    // A background tab runs no timers; only the clock moves.
    vi.advanceTimersByTime(40000)
    act(() => {
      document.dispatchEvent(new Event('visibilitychange'))
    })

    expect(screen.getByRole('status')).toHaveTextContent('This is taking longer than usual…')
  })
})

describe('waiting screen announcements', () => {
  it('announces each distinct line once and leaves the line alone for a retarget with the same text', () => {
    const first = wait({ stage: 'awaiting_video_slot' })
    const view = render(<PlaybackWaitingScreen waiting={first} preview={preview} />)
    advance(3000)
    const status = screen.getByRole('status')
    const mutations: MutationRecord[] = []
    const observer = new MutationObserver(records => mutations.push(...records))
    observer.observe(status, { subtree: true, childList: true, characterData: true })

    view.rerender(
      <PlaybackWaitingScreen
        waiting={{ ...first, target: 135, request: 2 }}
        preview={preview}
      />
    )
    observer.takeRecords().forEach(record => mutations.push(record))
    expect(mutations).toHaveLength(0)

    view.rerender(
      <PlaybackWaitingScreen
        waiting={{ ...first, stage: 'producing', target: 135, request: 2 }}
        preview={preview}
      />
    )
    observer.takeRecords().forEach(record => mutations.push(record))
    observer.disconnect()

    expect(screen.getByRole('status')).toBe(status)
    expect(status).toHaveTextContent('Preparing the video from 2:15…')
    expect(mutations.length).toBeGreaterThan(0)
  })
})

describe('waiting screen placeholder', () => {
  it('shows the preview frame of the skip target', () => {
    const { container } = render(<PlaybackWaitingScreen waiting={wait({ target: 125 })} preview={preview} />)

    const frame = container.querySelector('svg image')

    // 125 s is frame 12: the third cell of the third row.
    expect(frame).toHaveAttribute('href', preview.url)
    expect(frame).toHaveAttribute('x', '-320')
    expect(frame).toHaveAttribute('y', '-180')
    expect(container.querySelector('img')).toBeNull()
  })

  it('dims the live frame and shows the spinner for a disc title skip without a preview', () => {
    const { container } = render(<PlaybackWaitingScreen waiting={wait({ target: 600 })} preview={null} />)

    advance(500)

    expect(container.querySelector('svg image')).toBeNull()
    expect(container.querySelector('img')).toBeNull()
    expect(getComputedStyle(plane(container)).backgroundColor).not.toBe('rgb(0, 0, 0)')
    expect(spinner()).not.toBeNull()
  })

  it('shows the backdrop of a movie that starts from the beginning', () => {
    const { container } = render(
      <PlaybackWaitingScreen waiting={wait({ cause: 'start', target: null, joined: false })} artwork={BACKDROP} preview={preview} />
    )

    expect(container.querySelector('img')).toHaveAttribute('src', `blob:${BACKDROP}`)
    expect(container.querySelector('svg image')).toBeNull()
  })

  it('shows black and the spinner for an episode without a still', () => {
    const { container } = render(
      <PlaybackWaitingScreen waiting={wait({ cause: 'start', target: null })} artwork={null} preview={preview} />
    )

    advance(500)

    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('svg image')).toBeNull()
    expect(getComputedStyle(plane(container)).backgroundColor).toBe('rgb(0, 0, 0)')
    expect(spinner()).not.toBeNull()
  })

  it('starts at a saved position on the artwork and moves once to the preview frame when it arrives', () => {
    const start = wait({ cause: 'start', target: 125 })
    const view = render(<PlaybackWaitingScreen waiting={start} artwork={BACKDROP} preview={null} />)
    expect(view.container.querySelector('img')).toHaveAttribute('src', `blob:${BACKDROP}`)

    view.rerender(<PlaybackWaitingScreen waiting={start} artwork={BACKDROP} preview={preview} />)

    expect(view.container.querySelector('img')).toBeNull()
    expect(view.container.querySelector('svg image')).toHaveAttribute('x', '-320')
  })

  it('keeps the live frame of a change until its captured frame arrives, then shows that frame', () => {
    const change = wait({ cause: 'change', change: 'quality', target: null })
    const view = render(<PlaybackWaitingScreen waiting={change} preview={preview} />)
    expect(view.container.querySelector('img')).toBeNull()
    expect(getComputedStyle(plane(view.container)).backgroundColor).not.toBe('rgb(0, 0, 0)')

    view.rerender(<PlaybackWaitingScreen waiting={{ ...change, picture: 'blob:captured-frame' }} preview={preview} />)

    expect(view.container.querySelector('img')).toHaveAttribute('src', 'blob:captured-frame')
    expect(view.container.querySelector('svg image')).toBeNull()
  })

  it('dims the live frame of a stall', () => {
    const { container } = render(
      <PlaybackWaitingScreen waiting={wait({ cause: 'stall', target: null })} artwork={BACKDROP} preview={preview} />
    )

    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('svg image')).toBeNull()
  })
})
