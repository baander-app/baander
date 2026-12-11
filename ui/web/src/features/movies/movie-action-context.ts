import { createContext } from 'react'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'

export type MovieCardData = Pick<MovieResource,
  'publicId' | 'title' | 'year' | 'runtime' | 'rating' | 'posterUrl' |
  'originalLanguage' | 'watched' | 'progress' | 'defaultVideoPublicId' | 'backdropUrl'
> & {
  videos?: readonly {
    publicId: string
    duration?: number | null
    positionSeconds?: number | null
  }[]
}

export const MovieActionContext = createContext<{
  play: (movie: MovieCardData) => void
  chooseCollection: (movie: MovieCardData) => void
} | null>(null)
