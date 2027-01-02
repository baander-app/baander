import { Link, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useGetSongShow } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { ContentText } from '@/shared/typography'
import { textRole } from '@/shared/theme'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { DirectorBrowseError, DirectorBrowseLoading } from '../components/DirectorBrowseLayout'

const Page = styled.section`
  height: 100%;
  position: relative;
  overflow-y: auto;
  padding: var(--space-lg);
`

const Song = styled.div`
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-md);
  margin-top: var(--space-md);
`

const Names = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-xs);
`

const Unavailable = styled.p`
  ${textRole('body')}
`

export function SongDetailPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  const song = useGetSongShow(publicId)
  const playTrack = usePlayerStore(state => state.playTrack)
  const track = song.data?.data
  useDocumentTitle(track?.title)
  return (
    <Page>
      <Link to="/music/songs">Back to Songs</Link>
      {song.isLoadingError ? <DirectorBrowseError retry={song.refetch} /> : song.isPending || !track ? <DirectorBrowseLoading /> : (
        <Song>
          <Names>
            <ContentText text={track.title} language={track.albumLanguage} textRole="title-lg" element="h1" />
            {track.artistName ? <ContentText text={track.artistName} textRole="body" element="p" /> : null}
            <Link to={`/music/albums/${track.albumId}`}>
              <ContentText text={track.albumName || 'View album'} language={track.albumLanguage} textRole="body" element="span" />
            </Link>
          </Names>
          <Button
            disabled={!track.available}
            onClick={() => playTrack({
              publicId: track.publicId,
              title: track.title,
              available: track.available,
              artistName: track.artistName ?? undefined,
              albumPublicId: track.albumId,
              albumName: track.albumName ?? undefined,
              duration: track.length ?? undefined,
            })}
          >
            Play
          </Button>
          {!track.available ? <Unavailable>This song is unavailable.</Unavailable> : null}
        </Song>
      )}
    </Page>
  )
}
