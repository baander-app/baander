import { Film } from 'lucide-react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { useMovieItemActions, type MovieItemProps } from '@/features/movies/hooks/use-movie-item-actions'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { VideoContextActions, VideoMoreActions } from './VideoActionMenu'

const Card = styled.article`
  min-width: 0;
  overflow: hidden;
  background: var(--color-card);
  border-radius: var(--radius-lg);
  border-inline-start: 3px solid transparent;

  &[data-selected='true'] {
    border-inline-start-color: var(--color-primary);
  }
`

const Poster = styled.button`
  position: relative;
  display: grid;
  place-items: center;
  width: 100%;
  aspect-ratio: 2 / 3;
  padding: 0;
  border: 0;
  background: var(--color-muted);
  color: var(--color-muted-foreground);
  cursor: pointer;

  &:focus-visible {
    z-index: 1;
    outline: 2px solid var(--color-ring);
    outline-offset: -2px;
  }
`

const PosterImage = styled.img`
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
`

const Caption = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-xs);
  min-width: 0;
  padding: var(--space-xs) var(--space-sm);

  > div {
    min-width: 0;
  }
`

const Title = styled(Link)`
  ${textRole('body-sm')}
  display: block;
  color: var(--color-foreground);
  text-decoration: none;

  span {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &:hover {
    text-decoration: underline;
  }
`

const Metadata = styled.div`
  ${textRole('caption')}
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-xs);
  color: var(--color-muted-foreground);
`

export function MovieGridItem({ movie, ...props }: MovieItemProps) {
  const menu = useMovieItemActions({ movie, ...props })
  const importedImage = useImageBlob(movie.posterUrl?.startsWith('/api/') ? movie.posterUrl : null)
  const image = movie.posterUrl?.startsWith('/api/') ? importedImage.src : movie.posterUrl

  return (
    <>
      <VideoContextActions actions={menu.actions} onOpenChange={menu.setMenuOpen}>
        <Card data-selected={menu.selected}>
          <Poster
            type="button"
            data-movie-id={movie.publicId}
            aria-label={`Preview ${movie.title}`}
            aria-pressed={menu.selected}
            onClick={menu.selectMovie}
            onKeyDown={menu.handlePreviewKey}
          >
            {image ? <PosterImage src={image} alt="" loading="lazy" /> : <Film size={28} aria-hidden />}
          </Poster>
          <Caption>
            <div>
              <Title
                to={menu.detailUrl}
                onClick={menu.captureDetailLink}
              >
                <ContentText textRole="body-sm" text={movie.title} language={movie.originalLanguage} />
              </Title>
              <Metadata>
                {movie.year != null && <span>{movie.year}</span>}
                {movie.rating != null && <span>{movie.rating.toFixed(1)}</span>}
              </Metadata>
            </div>
            <VideoMoreActions label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen} />
          </Caption>
        </Card>
      </VideoContextActions>
      {menu.downloadDialog}
    </>
  )
}
