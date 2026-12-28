import { Button } from '@/shared/components/ui/button'
import styled from 'styled-components'
import { useCallback } from 'react'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { AlbumContextMenu } from './menus/AlbumContextMenu'
import { useSelectOrPlay } from '../hooks/use-select-or-play'
import { usePlayAlbum } from '../hooks/use-play-album'
import { ContentText } from '@/shared/typography'

const CardButton = styled(Button).attrs({ variant: 'ghost' })`
  height: auto;
  padding: 0;
  border: none;
  display: block;
  &:hover, &:active { background-color: var(--color-card); transform: none; }
  position: relative;
  overflow: hidden;
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  text-align: left;

`

const CoverArea = styled.div`
  aspect-ratio: 1;
  background-color: var(--color-secondary);
`

const CoverImage = styled.img`
  height: 100%;
  width: 100%;
  object-fit: cover;
`

const CoverPlaceholder = styled.div`
  display: flex;
  height: 100%;
  width: 100%;
  align-items: center;
  justify-content: center;
`

const PlaceholderIcon = styled.svg`
  color: color-mix(in srgb, var(--color-muted-foreground) 20%, transparent);
`

const InfoArea = styled.div`
  padding: 0.5rem;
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

interface AlbumGridItemProps {
  publicId: string
  title: string
  /** The album's stored release language, which its title takes. */
  language?: string | null
  artistName?: string
  artistPublicId?: string
  imageUrl?: string | null
}

export function AlbumGridItem({ publicId, title, language, artistName, artistPublicId, imageUrl }: AlbumGridItemProps) {
  const { src } = useImageBlob(imageUrl)
  const { playAlbum } = usePlayAlbum()

  const play = useCallback(() => playAlbum(publicId, title), [publicId, title, playAlbum])
  const clicks = useSelectOrPlay('album', publicId, play)

  return (
    <AlbumContextMenu album={{ publicId, title, artistName, artistPublicId }}>
      <CardButton
        type="button"
        {...clicks}
      >
      {/* Cover */}
      <CoverArea>
        {src ? (
          <CoverImage src={src} alt={title} loading="lazy" />
        ) : (
          <CoverPlaceholder>
            <PlaceholderIcon width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
              <circle cx="12" cy="12" r="10" />
              <circle cx="12" cy="12" r="3" />
            </PlaceholderIcon>
          </CoverPlaceholder>
        )}
      </CoverArea>

      {/* Info */}
      <InfoArea>
        <Title textRole="body-sm" text={title} language={language} element="p" />
        {artistName && (
          <ArtistName textRole="caption" text={artistName} element="p" />
        )}
      </InfoArea>
    </CardButton>
    </AlbumContextMenu>
  )
}
