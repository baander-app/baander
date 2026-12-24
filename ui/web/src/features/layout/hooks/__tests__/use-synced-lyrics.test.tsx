import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { updateTime } from '@/features/player/stores/player-time-tracker'
import { FOLLOW_PAUSE_MS, useSyncedLyrics } from '../use-synced-lyrics'

const { seekTo } = vi.hoisted(() => ({ seekTo: vi.fn() }))

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (state: unknown) => unknown) => selector({ seekTo }),
}))

const TEXT = '[offset:0]\n[00:01]One\n[00:02]Two\n[00:03]Three'
const scrollTo = vi.fn()

function Lines({ text }: { text: string }) {
  const { lines, activeIndex, paused, scrollProps, setLine, seekToLine } = useSyncedLyrics(text)

  return (
    <div data-testid="container" {...scrollProps}>
      <p>{paused ? 'paused' : 'following'}</p>
      {lines.map((line, index) => (
        <div
          key={index}
          ref={(element) => { setLine(index, element) }}
          aria-current={index === activeIndex}
          onClick={() => seekToLine(line)}
        >
          {line.content}
        </div>
      ))}
    </div>
  )
}

const at = (seconds: number) => act(() => updateTime(seconds))
const wait = (milliseconds: number) => act(() => vi.advanceTimersByTime(milliseconds))
const container = () => screen.getByTestId('container')
const active = () => screen.queryAllByText(/One|Two|Three/).find((line) => line.getAttribute('aria-current') === 'true')?.textContent

describe('useSyncedLyrics', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    globalThis.ResizeObserver = class { observe() {} disconnect() {} } as unknown as typeof ResizeObserver
    Element.prototype.scrollTo = scrollTo
    updateTime(0)
    render(<Lines text={TEXT} />)
    scrollTo.mockClear()
    seekTo.mockClear()
  })

  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  it('marks the line of the current position at once', () => {
    expect(active()).toBeUndefined()

    at(2)
    expect(active()).toBe('Two')

    at(1.5)
    expect(active()).toBe('One')
  })

  it('goes on following after its own scrolling', () => {
    for (const seconds of [1, 2, 3]) {
      at(seconds)
      fireEvent.scroll(container())
      expect(screen.getByText('following')).toBeInTheDocument()
    }

    expect(scrollTo).toHaveBeenCalledTimes(3)
  })

  it.each([
    ['the wheel', () => fireEvent.wheel(container())],
    ['a touch', () => fireEvent.touchMove(container())],
    ['the scroll bar', () => fireEvent.pointerDown(container())],
    ['a key', () => fireEvent.keyDown(container(), { key: 'PageDown' })],
  ])('leaves the lines where the listener moved them with %s, for a while', (_, move) => {
    move()
    expect(screen.getByText('paused')).toBeInTheDocument()

    // The momentum of the movement extends the pause.
    wait(FOLLOW_PAUSE_MS - 1)
    fireEvent.scroll(container())
    wait(FOLLOW_PAUSE_MS - 1)
    at(3)
    expect(active()).toBe('Three')
    expect(scrollTo).not.toHaveBeenCalled()

    wait(1)
    expect(screen.getByText('following')).toBeInTheDocument()
    expect(scrollTo).toHaveBeenCalledTimes(1)
  })

  it('does not take a press on a line, or a key that does not scroll, for scrolling', () => {
    fireEvent.pointerDown(screen.getByText('One'))
    fireEvent.keyDown(container(), { key: 'l' })

    expect(screen.getByText('following')).toBeInTheDocument()
  })

  it('goes to a chosen line and follows again from there', () => {
    fireEvent.wheel(container())
    fireEvent.click(screen.getByText('Three'))

    expect(seekTo).toHaveBeenCalledWith(3)
    expect(screen.getByText('following')).toBeInTheDocument()
  })
})

it('follows the next song although the listener scrolled in the one before', () => {
  globalThis.ResizeObserver = class { observe() {} disconnect() {} } as unknown as typeof ResizeObserver
  Element.prototype.scrollTo = scrollTo
  const { rerender } = render(<Lines text={TEXT} />)
  fireEvent.wheel(container())
  expect(screen.getByText('paused')).toBeInTheDocument()

  rerender(<Lines text={'[00:01]Four'} />)
  expect(screen.getByText('following')).toBeInTheDocument()
  cleanup()
})
