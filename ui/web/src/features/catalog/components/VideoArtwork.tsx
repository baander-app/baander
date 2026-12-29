import { Film } from 'lucide-react'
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
  wide?: boolean
  className?: string
}

export function VideoArtwork({ source, wide = false, className }: VideoArtworkProps) {
  const { element, src: image } = useVisibleImageBlob<HTMLSpanElement>(source)

  return (
    <Artwork ref={element} className={className} aria-hidden="true" $wide={wide}>
      {image ? <img src={image} loading="lazy" alt="" /> : <Film size={24} />}
    </Artwork>
  )
}
