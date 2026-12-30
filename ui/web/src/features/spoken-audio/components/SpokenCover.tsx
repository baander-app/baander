import type { LucideIcon } from 'lucide-react'
import styled from 'styled-components'
import { useVisibleImageBlob } from '@/shared/hooks/use-visible-image-blob'

/** Covers are square or as tall as those of printed books, so the square cell shows all of either. */
const Cell = styled.span`
  display: grid;
  grid-template: minmax(0, 1fr) / minmax(0, 1fr);
  place-items: center;
  width: 100%;
  aspect-ratio: 1;
  overflow: hidden;
  background-color: var(--color-muted);
  color: var(--color-muted-foreground);

  img {
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  svg {
    width: 30%;
    height: 30%;
  }
`

export interface CoverProps {
  source: string | null
  className?: string
}

/** The cover of a book, a show or an episode, and `icon` in its place without one. */
export function SpokenCover({ source, icon: Icon, className }: CoverProps & { icon: LucideIcon }) {
  const { element, src } = useVisibleImageBlob<HTMLSpanElement>(source)

  return (
    <Cell ref={element} className={className} aria-hidden="true">
      {src && <img src={src} loading="lazy" alt="" />}
      {source === null && <Icon strokeWidth={1.25} />}
    </Cell>
  )
}
