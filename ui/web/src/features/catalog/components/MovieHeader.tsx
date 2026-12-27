import type { ReactNode } from 'react'
import styled from 'styled-components'
import { Play } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import type { MovieDetail } from '../types'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const Container = styled.div`
  position: relative;
`

const BackdropArea = styled.div`
  position: absolute;
  inset: 0;
  height: 20rem;
  overflow: hidden;
`

const BackdropImage = styled.img`
  height: 100%;
  width: 100%;
  object-fit: cover;
`

const BackdropScrim = styled.div`
  position: absolute;
  inset: 0;
  background-color: var(--color-background);
  opacity: 0.18;
`

const Content = styled.div`
  position: relative;
  display: flex;
  gap: 1.5rem;
  flex-wrap: wrap;
  padding: 2rem 1.5rem 1.5rem;
`

const PosterArea = styled.div`
  flex-shrink: 0;
`

const PosterImage = styled.img`
  aspect-ratio: 2/3;
  width: 12rem;
  border-radius: var(--radius-lg);
`

const PosterPlaceholder = styled.div`
  display: flex;
  aspect-ratio: 2/3;
  width: 12rem;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
`

const PlaceholderIcon = styled.svg`
  height: 4rem;
  width: 4rem;
  color: color-mix(in srgb, var(--color-muted-foreground) 30%, transparent);
`

const MetaArea = styled.div`
  min-width: 0;
  flex: 1 1 12rem;
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  gap: 0.5rem;
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background: color-mix(in srgb, var(--color-background) 94%, transparent);
`

const MetaRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const Dot = styled.span`
  margin: 0 0.25rem;
`

const StarIcon = styled.svg`
  height: 0.875rem;
  width: 0.875rem;
  color: var(--color-warning);
`

const Tagline = styled.p`
  ${textRole('body')}
  font-style: italic;
  color: var(--color-muted-foreground);
`

const PlaybackActions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
  margin-block-start: var(--space-sm);
`

const Unplayable = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

interface MovieHeaderProps {
  movie: Pick<MovieDetail, 'title' | 'year' | 'tagline' | 'runtime' | 'rating' | 'posterUrl' | 'backdropUrl' | 'videos' | 'originalLanguage'>
  onPlay: () => void
  /** Why the chosen version cannot play on this server, shown in place of Play. */
  unplayable?: string
  versionControl?: ReactNode
  /** The button that opens the movie's other actions, last in the row of Play. */
  moreActions?: ReactNode
}

export function MovieHeader({ movie, onPlay, unplayable, versionControl, moreActions }: MovieHeaderProps) {
  const hasVideo = movie.videos && movie.videos.length > 0
  const runtime = movie.runtime
    ? `${Math.floor(movie.runtime / 60)}h ${movie.runtime % 60}m`
    : null

  return (
    <Container>
      {/* Backdrop */}
      {movie.backdropUrl && (
        <BackdropArea>
          <BackdropImage src={movie.backdropUrl} alt="" />
          <BackdropScrim />
        </BackdropArea>
      )}

      {/* Content */}
      <Content>
        {/* Poster */}
        <PosterArea>
          {movie.posterUrl ? (
            <PosterImage src={movie.posterUrl} alt={movie.title} width={192} />
          ) : (
            <PosterPlaceholder>
              <PlaceholderIcon viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5}>
                <rect x="2" y="2" width="20" height="20" rx="2" />
              </PlaceholderIcon>
            </PosterPlaceholder>
          )}
        </PosterArea>

        {/* Metadata */}
        <MetaArea>
          <MetaRow>
            {movie.year && <span>{movie.year}</span>}
            {runtime && <><Dot>·</Dot><span>{runtime}</span></>}
            {movie.rating && (
              <>
                <Dot>·</Dot>
                <span style={{ display: 'flex', alignItems: 'center', gap: '0.25rem' }}>
                  <StarIcon viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></StarIcon>
                  {movie.rating.toFixed(1)}
                </span>
              </>
            )}
          </MetaRow>

          <ContentText textRole="title-lg" text={movie.title} language={movie.originalLanguage} element="h1" />

          {movie.tagline && (
            <Tagline>&ldquo;<ContentText textRole="body" text={movie.tagline} />&rdquo;</Tagline>
          )}

          {(hasVideo || moreActions) && (
            <PlaybackActions>
              {hasVideo && (unplayable ? (
                <Unplayable>{unplayable}</Unplayable>
              ) : (
                <Button onClick={onPlay} size="lg">
                  <Play size={18} fill="currentColor" />
                  Play
                </Button>
              ))}
              {hasVideo && versionControl}
              {moreActions}
            </PlaybackActions>
          )}
        </MetaArea>
      </Content>
    </Container>
  )
}
