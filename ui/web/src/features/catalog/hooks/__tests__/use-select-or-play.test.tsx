import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useSelectOrPlay } from '../use-select-or-play'

const play = vi.fn()

function Card() {
  return <button type="button" {...useSelectOrPlay('album', 'tones', play)}>Tones</button>
}

function click(detail: number) {
  fireEvent.click(screen.getByRole('button'), { detail })
}

const panel = () => useContextPanelStore.getState()

describe('useSelectOrPlay', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    play.mockClear()
    useContextPanelStore.setState({ isOpen: false, selectedItem: null, activeTab: 'queue' })
  })

  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  it('plays on a double click and leaves the closed panel closed', () => {
    render(<Card />)
    click(1)
    act(() => vi.advanceTimersByTime(200))
    click(2)
    fireEvent.doubleClick(screen.getByRole('button'))
    act(() => vi.advanceTimersByTime(1000))

    expect(play).toHaveBeenCalledOnce()
    expect(panel().isOpen).toBe(false)
  })

  it('opens the closed panel once no second click has followed', () => {
    render(<Card />)
    click(1)
    expect(panel().isOpen).toBe(false)
    act(() => vi.advanceTimersByTime(1000))

    expect(panel()).toMatchObject({ isOpen: true, selectedItem: { type: 'album', publicId: 'tones' } })
    expect(play).not.toHaveBeenCalled()
  })

  it.each([
    ['the panel is open', true, 1],
    ['the keyboard clicks', false, 0],
  ])('selects at once when %s', (_, isOpen, detail) => {
    useContextPanelStore.setState({ isOpen })
    render(<Card />)
    click(detail)

    expect(panel()).toMatchObject({ isOpen: true, selectedItem: { type: 'album', publicId: 'tones' } })
  })

  it('opens nothing for a card that is gone by then', () => {
    const { unmount } = render(<Card />)
    click(1)
    unmount()
    act(() => vi.advanceTimersByTime(1000))

    expect(panel().isOpen).toBe(false)
  })
})
