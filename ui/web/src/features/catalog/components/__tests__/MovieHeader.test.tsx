import { describe, it, expect } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MovieHeader } from '../MovieHeader'
import type { MovieDetail } from '../../types'

describe('MovieHeader', () => {
  it('detects the localised title and tagline languages from their text', () => {
    render(<MovieHeader movie={{ title: 'Spirited Away', tagline: '続きを見る' }} onPlay={() => {}} />)

    expect(screen.getByRole('heading', { name: 'Spirited Away' })).toHaveAttribute('lang', 'en')
    expect(screen.getByText('続きを見る')).toHaveAttribute('lang', 'ja')
  })

  it('puts the other actions last in the row of Play, so that they take no width from the picture', () => {
    render(
      <MovieHeader
        movie={{ title: 'Kite Season', videos: [{ publicId: 'video' }] as MovieDetail['videos'] }}
        onPlay={() => {}}
        moreActions={<button type="button">More</button>}
      />,
    )

    const row = screen.getByRole('button', { name: 'Play' }).parentElement!
    expect(row.lastElementChild).toBe(screen.getByRole('button', { name: 'More' }))
  })

  it('keeps the other actions of a movie without a video', () => {
    render(<MovieHeader movie={{ title: 'Kite Season' }} onPlay={() => {}} moreActions={<button type="button">More</button>} />)

    expect(screen.getByRole('button', { name: 'More' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Play' })).not.toBeInTheDocument()
  })
})
