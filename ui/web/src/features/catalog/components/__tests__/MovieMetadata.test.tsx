import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import { MovieMetadata } from '../MovieMetadata'

describe('MovieMetadata', () => {
  it('lists each version with its frame size', () => {
    render(
      <MovieMetadata
        movie={{
          overview: null,
          originalLanguage: null,
          runtime: null,
          tmdbId: null,
          imdbId: null,
          videos: [
            { publicId: 'first', width: 1920, height: 1080, duration: 125 },
            { publicId: 'second', width: 720, height: 480, duration: 9132 },
          ],
        } as Parameters<typeof MovieMetadata>[0]['movie']}
      />
    )

    expect(screen.getByText('1920 × 1080')).toBeInTheDocument()
    expect(screen.getByText('720 × 480')).toBeInTheDocument()
  })
})
