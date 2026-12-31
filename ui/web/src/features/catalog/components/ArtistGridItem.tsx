import { Button } from '@/shared/components/ui/button'
import { UserRound } from 'lucide-react'
import styled from 'styled-components'
import { useCallback } from 'react'
import { ArtistContextMenu } from './menus/ArtistContextMenu'
import { useSelectOrPlay } from '../hooks/use-select-or-play'
import { usePlayArtist } from '../hooks/use-play-artist'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const CardButton = styled(Button).attrs({ variant: 'ghost' })`
  height: auto;
  padding: 0;
  border: none;
  display: block;
  &:hover, &:active { background-color: var(--color-card); transform: none; }
  overflow: hidden;
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  text-align: left;
  transition: opacity 60ms ease-out, transform 60ms ease-out;

`

const CoverArea = styled.div`
  aspect-ratio: 1;
  background-color: var(--color-secondary);
`

const Placeholder = styled.div`
  display: flex;
  height: 100%;
  width: 100%;
  align-items: center;
  justify-content: center;
`

const PlaceholderIcon = styled(UserRound)`
  color: color-mix(in srgb, var(--color-muted-foreground) 20%, transparent);
`

const InfoArea = styled.div`
  padding: 0.5rem;
`

const Name = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
  color: var(--color-foreground);
`

const AlbumCount = styled.p`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface ArtistGridItemProps {
  publicId: string
  name: string
  albumCount?: number
}

export function ArtistGridItem({ publicId, name, albumCount }: ArtistGridItemProps) {
  const { playArtist } = usePlayArtist()

  const play = useCallback(() => playArtist(publicId, name), [publicId, name, playArtist])
  const clicks = useSelectOrPlay('artist', publicId, play)

  return (
    <ArtistContextMenu artist={{ publicId, name }}>
      <CardButton
        type="button"
        {...clicks}
      >
      <CoverArea>
        <Placeholder>
          <PlaceholderIcon size={32} strokeWidth={1.5} aria-hidden="true" />
        </Placeholder>
      </CoverArea>
      <InfoArea>
        <Name textRole="body-sm" text={name} element="p" />
        {albumCount !== undefined && (
          <AlbumCount>
            {albumCount} {albumCount === 1 ? 'album' : 'albums'}
          </AlbumCount>
        )}
      </InfoArea>
    </CardButton>
    </ArtistContextMenu>
  )
}
