import { fireEvent, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import type { VideoExtraResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { ExtrasRow } from '../ExtrasRow'

describe('extras shelf', () => {
  it('keeps a long shelf scrollable without mounting every file', async () => {
    const width = vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(416)
    const play = vi.fn()
    const extras: VideoExtraResource[] = Array.from({ length: 55 }, (_, index) => ({
      publicId: `video-${index}`,
      placementPublicId: `placement-${index}`,
      videoPublicId: `video-${index}`,
      kind: index === 54 ? 'interview' : 'trailer',
      width: null,
      height: null,
      duration: null,
      videoBitrate: null,
      positionSeconds: null,
      lastPlayedAt: null,
      disc: null,
    }))

    try {
      render(<ExtrasRow extras={extras} onPlay={play} />)
      expect(screen.getAllByRole('button').length).toBeLessThan(extras.length)
      expect(screen.queryByRole('button', { name: 'Play Interview' })).not.toBeInTheDocument()

      const shelf = screen.getByLabelText('Extra files')
      shelf.scrollLeft = extras.length * 208 - 416
      fireEvent.scroll(shelf)
      fireEvent.click(await screen.findByRole('button', { name: 'Play Interview' }))

      expect(play).toHaveBeenCalledExactlyOnceWith({
        titleKind: 'extra',
        titleId: 'placement-54',
        videoId: 'video-54',
        startSeconds: 0,
        title: 'Interview',
        duration: null,
      })
    } finally {
      width.mockRestore()
    }
  })

  it('names disc titles by number and length, and by disc when several discs share the shelf', () => {
    const play = vi.fn()
    const title = (disc: string, number: number, duration: number): VideoExtraResource => ({
      publicId: `${disc}-${number}`,
      placementPublicId: `placement-${disc}-${number}`,
      videoPublicId: `video-${disc}-${number}`,
      kind: 'other',
      width: 720,
      height: 576,
      duration,
      videoBitrate: null,
      positionSeconds: null,
      lastPlayedAt: null,
      disc: { name: disc, format: 'dvd', title: number },
    })

    const { rerender } = render(<ExtrasRow extras={[title('Disc 2', 7, 980)]} onPlay={play} />)

    expect(screen.getByText('Title 7 (16:20)')).toBeInTheDocument()
    expect(screen.queryByText('Disc 2')).not.toBeInTheDocument()

    rerender(<ExtrasRow extras={[title('Disc 1', 2, 25), title('Disc 2', 2, 2)]} onPlay={play} />)
    fireEvent.click(screen.getByRole('button', { name: 'Play Title 2 (00:02) · Disc 2' }))

    expect(screen.getByText('Disc 1')).toBeInTheDocument()
    expect(play).toHaveBeenCalledExactlyOnceWith({
      titleKind: 'extra',
      titleId: 'placement-Disc 2-2',
      videoId: 'video-Disc 2-2',
      startSeconds: 0,
      title: 'Title 2 (00:02) · Disc 2',
      duration: 2,
    })
  })
})
