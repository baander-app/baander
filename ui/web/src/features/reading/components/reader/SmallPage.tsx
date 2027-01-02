import type { ReactNode } from 'react'
import styled from 'styled-components'
import type { Size } from '@/features/reader/lib/geometry'
import { useDrawableImage } from '@/shared/hooks/use-drawable-image'
import { invertedPaper, PaperTint } from './page-paper'

/** The place keeps the page's proportions whether the picture is there or not. */
const Place = styled.span`
  position: relative;
  isolation: isolate;
  display: block;
  outline: 1px solid var(--color-border);
  background-color: var(--color-muted);
`

const Picture = styled.img`
  display: block;
  width: 100%;
  height: 100%;
  ${invertedPaper}
`

interface SmallPageProps {
  /** Null while the picture is on its way, and where there is none. */
  src: string | null
  size: Size
  /** What lies on the picture. */
  children?: ReactNode
}

/** A page as large as a thumb, on the paper of the reader. */
export function SmallPage({ src: arrived, size, children }: SmallPageProps) {
  const { src, onError } = useDrawableImage(arrived)

  return (
    <Place style={size}>
      {src && <Picture src={src} alt="" draggable={false} onError={onError} />}
      {src && <PaperTint />}
      {children}
    </Place>
  )
}
