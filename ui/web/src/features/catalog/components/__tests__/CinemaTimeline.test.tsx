import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, screen } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import { CinemaTimeline } from '../CinemaTimeline'

afterEach(() => { cleanup(); vi.restoreAllMocks() })

const setup = () => {
  const onSeek = vi.fn()
  render(<CinemaTimeline videoId="video" time={90} duration={180} buffered={120} disabled={false} previewUrl={null} onSeek={onSeek} />)
  return { onSeek, slider: screen.getByRole('slider', { name: 'Seek video' }) }
}

describe('Cinema timeline preview', () => {
  it('shows the last frame of the sprite for a time past its end', () => {
    // Ten frames, ten seconds apart, five to a row: the sprite ends at 100 s of a 180 s video.
    const information = {
      qualityChoices: [],
      audioTracks: [],
      subtitleTracks: [],
      chapters: [],
      preview: { state: 'ready' as const, url: null, interval: 10, width: 160, height: 90, columns: 5, count: 10 },
    }
    render(
      <CinemaTimeline
        videoId="video"
        time={0}
        duration={180}
        buffered={0}
        disabled={false}
        information={information}
        previewUrl="blob:timeline-preview"
        onSeek={vi.fn()}
      />
    )
    const timeline = screen.getByRole('slider', { name: 'Seek video' }).closest('[data-slot="slider"]')?.parentElement as HTMLElement
    vi.spyOn(timeline, 'getBoundingClientRect').mockReturnValue({ x: 0, y: 0, left: 0, right: 180, top: 0, bottom: 20, width: 180, height: 20, toJSON: () => ({}) })

    fireEvent(timeline, new MouseEvent('pointermove', { bubbles: true, clientX: 150 }))

    expect(screen.getByRole('img', { name: 'Video preview at 2:30' })).toHaveStyle({ backgroundPosition: '-640px -90px' })
  })
})

describe('Cinema timeline commits', () => {
  it('commits Home once when focus then moves to another control', () => {
    const { onSeek, slider } = setup()
    fireEvent.keyDown(slider, { key: 'Home' })
    expect(onSeek).toHaveBeenCalledExactlyOnceWith(0)
    fireEvent.blur(slider)
    expect(onSeek).toHaveBeenCalledExactlyOnceWith(0)
  })

  it('commits an unfinished pointer draft when focus leaves the timeline', () => {
    const { onSeek, slider } = setup()
    const root = slider.closest('[data-slot="slider"]') as HTMLElement
    vi.spyOn(root, 'getBoundingClientRect').mockReturnValue({ x: 0, y: 0, left: 0, right: 180, top: 0, bottom: 20, width: 180, height: 20, toJSON: () => ({}) })
    root.setPointerCapture = vi.fn()
    root.hasPointerCapture = vi.fn(() => false)
    const event = new MouseEvent('pointerdown', { bubbles: true, clientX: 45, clientY: 10, button: 0 })
    Object.defineProperty(event, 'pointerId', { value: 1 })
    fireEvent(root, event)
    expect(onSeek).not.toHaveBeenCalled()
    fireEvent.blur(slider)
    expect(onSeek).toHaveBeenCalledExactlyOnceWith(45)
  })
})
