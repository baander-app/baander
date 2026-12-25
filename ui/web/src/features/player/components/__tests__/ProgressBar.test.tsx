import { act, render, screen, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ProgressBar } from '../ProgressBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { updateTime } from '@/features/player/stores/player-time-tracker'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { declaration, renderWithCss, rulesForElement } from '@/shared/theme/__tests__/css-text'

const originalSeek = usePlayerStore.getState().seekTo
const seekTo = vi.fn()

describe('progress control', () => {
  beforeEach(() => {
    seekTo.mockClear()
    usePlayerStore.setState({ duration: 30, playbackRecovery: 'none', seekTo })
    updateTime(10)
  })

  afterEach(() => {
    act(() => {
      updateTime(0)
      usePlayerStore.setState({ duration: 0, seekTo: originalSeek })
    })
  })

  it('observes clock updates without issuing a seek', () => {
    render(<ProgressBar />)
    act(() => updateTime(12))
    expect(screen.getByRole('slider', { name: 'Seek' })).toHaveAttribute('aria-valuenow', '12')
    expect(screen.getByText('0:12')).toBeVisible()
    expect(seekTo).not.toHaveBeenCalled()
  })

  it('shows the length of the track until the media reports one, and only then seeks', () => {
    const currentTrack = usePlayerStore.getState().currentTrack
    usePlayerStore.setState({ duration: 0, currentTrack: { publicId: 'song-1', title: 'Tone 2', duration: 240 } as never })
    updateTime(22)
    render(<ProgressBar />)
    const slider = screen.getByRole('slider', { name: 'Seek' })

    expect(screen.getByText('4:00')).toBeVisible()
    expect(slider).toHaveAttribute('aria-valuenow', '22')
    expect(slider).toHaveAttribute('data-disabled')
    act(() => usePlayerStore.setState({ duration: 241 }))
    expect(screen.getByText('4:01')).toBeVisible()
    expect(slider).not.toHaveAttribute('data-disabled')
    act(() => usePlayerStore.setState({ currentTrack }))
  })

  it('keeps a drag draft across clock updates and commits one seek on release', () => {
    render(<ProgressBar />)
    const thumb = screen.getByRole('slider', { name: 'Seek' })
    const slider = thumb.closest('[data-slot="slider"]') as HTMLElement
    vi.spyOn(slider, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 300 } as DOMRect)
    slider.setPointerCapture = vi.fn()
    slider.hasPointerCapture = vi.fn(() => true)
    slider.releasePointerCapture = vi.fn()
    const pointer = (type: string, clientX: number) => {
      const event = new Event(type, { bubbles: true })
      Object.assign(event, { clientX, pointerId: 1, button: 0 })
      fireEvent(slider, event)
    }
    pointer('pointerdown', 100)
    pointer('pointermove', 150)
    pointer('pointermove', 200)
    expect(seekTo).not.toHaveBeenCalled()
    expect(thumb).toHaveAttribute('aria-valuenow', '20')
    expect(screen.getByText('0:20')).toBeVisible()
    act(() => updateTime(11))
    expect(thumb).toHaveAttribute('aria-valuenow', '20')
    pointer('pointerup', 200)
    expect(seekTo).toHaveBeenCalledExactlyOnceWith(20)
    act(() => updateTime(22))
    expect(thumb).toHaveAttribute('aria-valuenow', '22')
  })

  it('seeks through keyboard input within the track duration', async () => {
    const user = userEvent.setup()
    render(<ProgressBar />)
    act(() => screen.getByRole('slider', { name: 'Seek' }).focus())
    await user.keyboard('{ArrowRight}')
    expect(seekTo).toHaveBeenLastCalledWith(11)
    await user.keyboard('{Home}')
    expect(seekTo).toHaveBeenLastCalledWith(0)
    await user.keyboard('{End}')
    expect(seekTo).toHaveBeenLastCalledWith(30)
  })

  it.each([0, -1, NaN, Infinity])('prevents seeking with unusable duration %s', async (duration) => {
    const user = userEvent.setup()
    usePlayerStore.setState({ duration })
    render(<ProgressBar />)
    const slider = screen.getByRole('slider', { name: 'Seek' })
    expect(slider).toHaveAttribute('data-disabled')
    expect(slider).toHaveAttribute('aria-valuenow', '0')
    await user.tab()
    await user.keyboard('{ArrowRight}')
    expect(seekTo).not.toHaveBeenCalled()
  })

  it('sets both time labels in the timecode role with tabular numerals', () => {
    const { container, cssText } = renderWithCss(<ProgressBar />)
    const labels = [...container.querySelectorAll('span')].filter((span) => /^\d+:\d{2}$/.test(span.textContent ?? ''))

    expect(labels).toHaveLength(2)
    for (const label of labels) {
      const [rule] = rulesForElement(label, cssText)

      expect(declaration(rule, 'font-family')).toBe('var(--font-mono)')
      expect(declaration(rule, 'font-size')).toBe('calc(var(--text-timecode-size) + var(--script-size-boost, 0px))')
      expect(declaration(rule, 'font-variant-numeric')).toBe('tabular-nums')
    }
  })

  it('keeps the timecode role at 12px or larger', () => {
    expect(Number.parseFloat(resolveTheme('dark', 'violet').text.timecodeSize)).toBeGreaterThanOrEqual(12)
  })
})
