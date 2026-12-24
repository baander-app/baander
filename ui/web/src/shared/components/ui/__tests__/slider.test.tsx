import { useState } from 'react'
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { Slider } from '../slider'

const reports = vi.fn()

/** Shows its own value while it is moved and the given one otherwise, as the seek and volume controls do. */
function Drafted({ value }: { value: number }) {
  const [draft, setDraft] = useState<number | null>(null)
  return (
    <Slider
      aria-label="Level"
      value={[draft ?? value]}
      onValueChange={([next]) => { reports('change', next); setDraft(next) }}
      onValueCommit={([next]) => { reports('commit', next); setDraft(null) }}
    />
  )
}

afterEach(() => { cleanup(); reports.mockClear() })

describe('slider', () => {
  it('reports the change of a keyboard step before its commit, so a draft does not outlive it', () => {
    const { rerender } = render(<Drafted value={50} />)
    const thumb = screen.getByRole('slider', { name: 'Level' })

    fireEvent.keyDown(thumb, { key: 'ArrowRight' })

    expect(reports.mock.calls).toEqual([['change', 51], ['commit', 51]])
    rerender(<Drafted value={60} />)
    expect(thumb).toHaveAttribute('aria-valuenow', '60')
  })

  it('commits a drag on release, also after a keyboard step', () => {
    render(<Drafted value={50} />)
    const thumb = screen.getByRole('slider', { name: 'Level' })
    const track = thumb.closest('[data-slot="slider"]') as HTMLElement
    vi.spyOn(track, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 100 } as DOMRect)
    track.setPointerCapture = vi.fn()
    track.hasPointerCapture = vi.fn(() => true)
    track.releasePointerCapture = vi.fn()
    const pointer = (type: string, clientX: number) => {
      const event = new Event(type, { bubbles: true })
      Object.assign(event, { clientX, pointerId: 1, button: 0 })
      fireEvent(track, event)
    }
    fireEvent.keyDown(thumb, { key: 'ArrowRight' })
    reports.mockClear()

    pointer('pointerdown', 20)
    pointer('pointermove', 30)
    expect(reports).not.toHaveBeenCalledWith('commit', expect.anything())
    pointer('pointerup', 30)

    expect(reports.mock.calls).toEqual([['change', 20], ['change', 30], ['commit', 30]])
  })
})
