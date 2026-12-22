import { Film } from 'lucide-react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { useMovieItemActions, type MovieItemProps } from '@/features/movies/hooks/use-movie-item-actions'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { interactiveTransition, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { VideoContextActions, VideoMoreActions } from './VideoActionMenu'

const Row = styled.tr`
  border-bottom: 1px solid var(--color-border);
  ${interactiveTransition(['background-color'])}

  &[data-selected='true'] > :first-child {
    border-inline-start-color: var(--color-primary);
  }

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 25%, transparent);
  }
`

const Cell = styled.td`
  ${textRole('body-sm')}
  padding: var(--space-sm);
  color: var(--color-muted-foreground);

  &:first-child {
    border-inline-start: 3px solid transparent;
  }
`

const Poster = styled.button`
  display: grid;
  place-items: center;
  width: 2.75rem;
  aspect-ratio: 2 / 3;
  padding: 0;
  border: 0;
  border-radius: var(--radius-sm);
  overflow: hidden;
  background: var(--color-muted);
  color: var(--color-muted-foreground);
  cursor: pointer;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  &:focus-visible {
    outline: 2px solid var(--color-ring);
  }
`

const MovieLink = styled(Link)`
  color: var(--color-foreground);
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
`

export function MovieListItem({ movie, ...props }: MovieItemProps) {
  const menu = useMovieItemActions({ movie, ...props })
  const importedImage = useImageBlob(movie.posterUrl?.startsWith('/api/') ? movie.posterUrl : null)
  const image = movie.posterUrl?.startsWith('/api/') ? importedImage.src : movie.posterUrl

  return (
    <>
      <VideoContextActions actions={menu.actions} onOpenChange={menu.setMenuOpen}>
        <Row data-selected={menu.selected}>
          <Cell>
            <Poster
              type="button"
              data-movie-id={movie.publicId}
              aria-label={`Preview ${movie.title}`}
              aria-pressed={menu.selected}
              onClick={menu.selectMovie}
              onKeyDown={menu.handlePreviewKey}
            >
              {image ? <img src={image} alt="" loading="lazy" /> : <Film size={16} aria-hidden />}
            </Poster>
          </Cell>
          <Cell>
            <MovieLink
              to={menu.detailUrl}
              onClick={menu.captureDetailLink}
            >
              <ContentText textRole="body-sm" text={movie.title} language={movie.originalLanguage} />
            </MovieLink>
          </Cell>
          <Cell>{movie.year ?? '—'}</Cell>
          <Cell>{movie.rating?.toFixed(1) ?? '—'}</Cell>
          <Cell>
            <VideoMoreActions label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen} />
          </Cell>
        </Row>
      </VideoContextActions>
      {menu.downloadDialog}
    </>
  )
}
