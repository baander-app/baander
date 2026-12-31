import { Film, Tv } from 'lucide-react'
import styled from 'styled-components'
import { useVisibleImageBlob } from '@/shared/hooks/use-visible-image-blob'

const Artwork = styled.span<{ $wide: boolean }>`
  display: grid;
  place-items: center;
  aspect-ratio: ${({ $wide }) => $wide ? '16 / 9' : '2 / 3'};
  overflow: hidden;
  background: var(--color-muted);
  color: var(--color-muted-foreground);
  border-radius: var(--radius-lg);

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
`

interface VideoArtworkProps {
  source?: string | null
  /** What the picture is of, whose icon stands in for a missing one. */
  kind?: 'movie' | 'tv'
  wide?: boolean
  className?: string
}

export function VideoArtwork({ source, kind = 'movie', wide = false, className }: VideoArtworkProps) {
  const { element, src: image } = useVisibleImageBlob<HTMLSpanElement>(source)
  const Icon = kind === 'tv' ? Tv : Film

  return (
    <Artwork ref={element} className={className} aria-hidden="true" $wide={wide}>
      {image ? <img src={image} loading="lazy" alt="" /> : <Icon size={24} />}
    </Artwork>
  )
}
