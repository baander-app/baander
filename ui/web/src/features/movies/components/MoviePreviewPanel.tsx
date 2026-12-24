import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { VideoActionMenu } from '@/features/catalog/components/VideoActionMenu'
import { useGetMovieShow, type MovieResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useMovieItemActions } from '../hooks/use-movie-item-actions'

const Preview = styled.div`
  display: grid;
  flex: 1;
  min-width: 0;
  gap: var(--space-md);
  padding: var(--space-md);

  img {
    width: 100%;
    aspect-ratio: 16 / 9;
    object-fit: cover;
    border-radius: var(--radius-lg);
  }

  h2 {
    margin: 0;
  }
`

const DetailLink = styled(Link)`
  ${textRole('body-sm')}
  color: var(--color-primary);
`

function MoviePreview({ movie }: { movie: MovieResource }) {
  const menu = useMovieItemActions({ movie })
  const imageUrl = movie.backdropUrl ?? movie.posterUrl
  const imageBlob = useImageBlob(imageUrl?.startsWith('/api/') ? imageUrl : null)
  const image = imageUrl?.startsWith('/api/') ? imageBlob.src : imageUrl
  const summary = movie.overview || movie.summary

  return (
    <>
      <VideoActionMenu label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen}>
        <Preview>
          {image && <img src={image} alt="" />}
          <ContentText element="h2" textRole="title" text={movie.title} language={movie.originalLanguage} />
          {movie.year != null && <ContentText textRole="caption" text={String(movie.year)} />}
          {summary && <ContentText textRole="body" text={summary} language={movie.originalLanguage} />}
          <DetailLink to={menu.detailUrl}>Open details</DetailLink>
        </Preview>
      </VideoActionMenu>
      {menu.downloadDialog}
    </>
  )
}

export function MoviePreviewPanel({ publicId }: { publicId: string }) {
  const query = useGetMovieShow(publicId)
  const movie = query.data?.data

  if (query.isLoadingError) {
    return <Button variant="ghost" onClick={() => query.refetch()}>Retry loading movie</Button>
  }

  if (!movie) return <p role="status">Loading movie…</p>

  return <MoviePreview key={movie.publicId} movie={movie} />
}
