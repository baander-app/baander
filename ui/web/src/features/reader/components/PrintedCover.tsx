import type { Ref } from 'react'
import { BookOpen } from 'lucide-react'
import styled from 'styled-components'
import { useDrawableImage } from '@/shared/hooks/use-drawable-image'
import { useVisibleImageBlob } from '@/shared/hooks/use-visible-image-blob'

/** Mastheads run to the edge of the page, so the cell shows all of it instead of cropping it. */
const Cell = styled.span`
  display: grid;
  grid-template: minmax(0, 1fr) / minmax(0, 1fr);
  place-items: center;
  width: 100%;
  aspect-ratio: 2 / 3;
  overflow: hidden;
  background-color: var(--color-card);
  color: var(--color-muted-foreground);

  img {
    width: 100%;
    height: 100%;
    object-fit: contain;
  }
`

interface PrintedPictureProps {
  ref: Ref<HTMLSpanElement>
  /** Null while there is no picture. */
  src: string | null
  className?: string
}

export function PrintedPicture({ ref, src, className }: PrintedPictureProps) {
  const picture = useDrawableImage(src)

  return (
    <Cell ref={ref} className={className} aria-hidden="true">
      {picture.src ? <img src={picture.src} loading="lazy" alt="" onError={picture.onError} /> : <BookOpen size={28} strokeWidth={1.5} />}
    </Cell>
  )
}

interface PrintedCoverProps {
  source: string | null
  className?: string
}

export function PrintedCover({ source, className }: PrintedCoverProps) {
  const { element, src } = useVisibleImageBlob<HTMLSpanElement>(source)

  return <PrintedPicture ref={element} src={src} className={className} />
}
