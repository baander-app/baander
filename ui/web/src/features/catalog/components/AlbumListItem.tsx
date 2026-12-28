import styled from 'styled-components'
import { useCallback } from 'react'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { AlbumContextMenu } from './menus/AlbumContextMenu'
import { usePlayAlbum } from '../hooks/use-play-album'
import { interactiveTransition } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const Row = styled.tr`
  cursor: pointer;
  ${interactiveTransition(['color', 'background-color'])}

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

const ThumbCell = styled.td`
  width: 2.5rem;
  padding: 0.375rem 0.5rem;
`

const Thumbnail = styled.div`
  display: flex;
  height: 2.5rem;
  width: 2.5rem;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: var(--radius-sm);
  background-color: var(--color-secondary);
`

const CoverImage = styled.img`
  height: 100%;
  width: 100%;
  object-fit: cover;
`

const PlaceholderIcon = styled.svg`
  color: color-mix(in srgb, var(--color-muted-foreground) 20%, transparent);
`

const Cell = styled.td`
  padding: 0.375rem 0.5rem;
`

const Title = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
  color: var(--color-foreground);
`

const ArtistName = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

interface AlbumListItemProps {
  publicId: string
  title: string
  /** The album's stored release language, which its title takes. */
  language?: string | null
  artistName?: string
  artistPublicId?: string
  imageUrl?: string | null
}

export function AlbumListItem({ publicId, title, language, artistName, artistPublicId, imageUrl }: AlbumListItemProps) {
  const { src } = useImageBlob(imageUrl)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const { playAlbum } = usePlayAlbum()

  const handleClick = useCallback(() => {
    setSelectedItem({ type: 'album', publicId })
  }, [publicId, setSelectedItem])

  const handleDoubleClick = useCallback(() => {
    playAlbum(publicId, title)
  }, [publicId, title, playAlbum])

  return (
    <AlbumContextMenu album={{ publicId, title, artistName, artistPublicId }}>
      <Row
        onClick={handleClick}
        onDoubleClick={handleDoubleClick}
      >
      <ThumbCell>
        <Thumbnail>
          {src ? (
            <CoverImage src={src} alt="" loading="lazy" />
          ) : (
            <PlaceholderIcon width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
              <circle cx="12" cy="12" r="10" />
            </PlaceholderIcon>
          )}
        </Thumbnail>
      </ThumbCell>
      <Cell>
        <Title textRole="body-sm" text={title} language={language} element="p" />
      </Cell>
      <Cell>
        {artistName && <ArtistName textRole="body-sm" text={artistName} element="p" />}
      </Cell>
    </Row>
    </AlbumContextMenu>
  )
}
