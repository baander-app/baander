import { useEffect, useRef } from 'react'
import { useParams, useNavigate } from 'react-router-dom'
import { ChevronLeft } from 'lucide-react'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useBlurhashAccent } from '../hooks/use-blurhash-accent'
import { useArtistDetail } from '../hooks/use-artist-detail'
import { usePlayArtist } from '../hooks/use-play-artist'
import { ArtistDiscography } from '../components/ArtistDiscography'
import { FavoriteToggle } from '../components/FavoriteToggle'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { textRole } from '@/shared/theme'
import { ArtistPersonLink } from '../components/WorkPeople'
import { ContentText } from '@/shared/typography'

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const CompactHeader = styled.div`
  display: flex;
  min-height: 3rem;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
  border-bottom: 2px solid var(--accent-derived, var(--color-primary));
  padding: 0 1.5rem;
`

const Avatar = styled(ContentText)`
  display: flex;
  height: 2rem;
  width: 2rem;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background-color: var(--color-secondary);
  font-weight: 600;
  color: var(--color-muted-foreground);
`

const ArtistName = styled(ContentText)`
  min-width: 0;
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const AlbumCount = styled.span`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const Spacer = styled.div`
  flex: 1;
`

const ActionButtons = styled.div`
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 0.25rem;
`

const actionButton = css`
  height: auto;
  min-height: 1.75rem;
  gap: 0.25rem;
  padding: 0 0.5rem;
`

const ActionButton = styled(Button)`
  ${actionButton}
`

const FavoriteAction = styled(FavoriteToggle)`
  ${actionButton}
`

const DiscographyArea = styled.div`
  flex: 1;
  position: relative;
  overflow-y: auto;
  padding: 1rem 1.5rem;
`

const LoadMoreRow = styled.div`
  margin-top: 1rem;
  display: flex;
  justify-content: center;
`

const CenterMessage = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
`

const LoadingHeader = styled.div`
  display: flex;
  height: 3rem;
  align-items: center;
  gap: 0.75rem;
  padding: 0 1.5rem;
`

const LoadingContent = styled.div`
  flex: 1;
  padding: 0 1.5rem;
`

const LoadingGrid = styled.div`
  display: grid;
  gap: 1rem;
`

const LoadingGridItem = styled.div`
  /* wrapper for each skeleton album */
`

export function ArtistDetailPage() {
  const { publicId } = useParams<{ publicId: string }>()
  const navigate = useNavigate()
  const containerRef = useRef<HTMLDivElement>(null)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)

  const { artist, albums, albumCount, isPending, error, loadMore, hasNextPage } =
    useArtistDetail(publicId)

  // Select this artist in context panel
  useEffect(() => {
    if (publicId) {
      setSelectedItem({ type: 'artist', publicId }, { focus: false })
    }
  }, [publicId, setSelectedItem])

  const artistName: string = typeof artist?.name === 'string' ? artist.name : ''
  const coverImage = artist?.coverImage as Record<string, unknown> | null | undefined
  const artistBlurhash: string | null | undefined = typeof coverImage?.blurhash === 'string' ? coverImage.blurhash : null
  useBlurhashAccent(artistBlurhash, containerRef)
  useDocumentTitle(artistName)

  const { playArtist } = usePlayArtist()

  if (isPending || !publicId) {
    return (
      <PageContainer>
        <LoadingHeader>
          <Skeleton style={{ height: '2rem', width: '2rem', borderRadius: '50%' }} />
          <Skeleton style={{ height: '1.5rem', width: '1.5rem', borderRadius: '0.25rem' }} />
          <Skeleton style={{ height: '1.25rem', width: '10rem' }} />
          <Skeleton style={{ height: '1.25rem', width: '5rem' }} />
        </LoadingHeader>
        <LoadingContent>
          <LoadingGrid
            style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(180px, 1fr))' }}
          >
            {Array.from({ length: 6 }).map((_, i) => (
              <LoadingGridItem key={i}>
                <Skeleton style={{ aspectRatio: '1', borderRadius: '0.375rem' }} />
                <Skeleton style={{ marginTop: '0.5rem', height: '1rem', width: '75%', borderRadius: '0.25rem' }} />
                <Skeleton style={{ marginTop: '0.25rem', height: '0.75rem', width: '50%', borderRadius: '0.25rem' }} />
              </LoadingGridItem>
            ))}
          </LoadingGrid>
        </LoadingContent>
      </PageContainer>
    )
  }

  if (error || !artist) {
    return (
      <CenterMessage>
        <ErrorText>Failed to load artist</ErrorText>
        <Button variant="ghost" size="sm" onClick={() => navigate(-1)}>
          Go back
        </Button>
      </CenterMessage>
    )
  }

  const initial = artistName.charAt(0).toUpperCase()

  return (
    <PageContainer ref={containerRef}>
      {/* Compact header */}
      <CompactHeader>
        <Button
          variant="ghost"
          size="icon-xs"
          onClick={() => navigate(-1)}
          aria-label="Go back"
        >
          <ChevronLeft size={16} />
        </Button>

        <Avatar textRole="body-sm" text={initial} />

        <ArtistName textRole="title" text={artistName} element="h1" />

        {albumCount > 0 && (
          <AlbumCount>
            {albumCount} {albumCount === 1 ? 'album' : 'albums'}
          </AlbumCount>
        )}

        <ArtistPersonLink publicId={publicId} />

        <Spacer />

        <ActionButtons>
          <ActionButton
            variant="ghost"
            size="sm"
            aria-label="Play all"
            onClick={() => playArtist(publicId, artistName)}
          >
            Play
          </ActionButton>
          <ActionButton
            variant="ghost"
            size="sm"
            aria-label="Shuffle all"
            onClick={() => playArtist(publicId, artistName, { shuffle: true })}
          >
            Shuffle
          </ActionButton>
          <FavoriteAction kind="artist" publicId={publicId} size="sm" />
        </ActionButtons>
      </CompactHeader>

      {/* Discography */}
      <DiscographyArea>
        <ArtistDiscography albums={albums} isLoading={false} />
        {hasNextPage && (
          <LoadMoreRow>
            <Button variant="ghost" size="sm" onClick={loadMore}>
              Load more
            </Button>
          </LoadMoreRow>
        )}
      </DiscographyArea>
    </PageContainer>
  )
}
