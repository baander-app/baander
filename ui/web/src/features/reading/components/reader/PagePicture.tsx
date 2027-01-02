import { useEffect, useState, type ReactNode } from 'react'
import { VisuallyHidden } from 'radix-ui'
import styled, { css } from 'styled-components'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useDrawableImage } from '@/shared/hooks/use-drawable-image'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import type { PagePictures } from '../../services/page-pictures'
import { usePagePicture } from '../../services/use-page-pictures'
import { usePageText } from '../../services/use-reader-queries'
import { usePageLang } from './page-language'
import { invertedPaper, PaperTint } from './page-paper'

const Page = styled.div`
  position: relative;
  isolation: isolate;
  flex: none;
  height: 100%;
`

/** A shared edge between two pixels would let the background through, so the first page goes on under the second one. */
const underSecondPage = css`
  :not(:last-child) > & { width: calc(100% + 1px); }
  [data-right-to-left] > :not(:last-child) > & { left: -1px; }
`

const Picture = styled.img`
  position: absolute;
  inset: 0;
  display: block;
  width: 100%;
  height: 100%;
  pointer-events: none;

  ${underSecondPage}
  ${invertedPaper}
`

const Tint = styled(PaperTint)`
  ${underSecondPage}
`

const Blank = styled(Skeleton)`
  display: block;
  height: 100%;
  border-radius: 0;
`

const Waiting = styled.p`
  ${textRole('body')}
  position: absolute;
  top: calc(50% - 0.75em);
  right: 0;
  left: 0;
  margin: 0;
  color: var(--color-muted-foreground);
  text-align: center;
`

/** A wait below this is over before anybody has read about it. */
const WAIT_IS_NAMED_AFTER_MS = 1000

/** Says after a while which page is on its way, where nothing of it is there yet. */
function NamedWait({ page }: { page: number }) {
  const [isLong, setIsLong] = useState(false)
  useEffect(() => {
    const timer = setTimeout(() => setIsLong(true), WAIT_IS_NAMED_AFTER_MS)

    return () => clearTimeout(timer)
  }, [])

  return <Waiting aria-live="polite">{isLong && `Drawing page ${page}…`}</Waiting>
}

/** The page's words, which a picture cannot give to a screen reader. */
function PageText({ issueId, page }: { issueId: string; page: number }) {
  const { data: text } = usePageText(issueId, page)
  const lang = usePageLang()

  return text ? <VisuallyHidden.Root lang={lang}>{text}</VisuallyHidden.Root> : null
}

/** The stored cover, which is there at once, while the server draws the first page. */
function Cover({ url }: { url: string }) {
  const { src, onError } = useDrawableImage(useImageBlob(url).src)

  if (!src) return null

  return (
    <>
      <Picture src={src} alt="" draggable={false} onError={onError} />
      <Tint />
    </>
  )
}

interface PagePictureProps {
  issueId: string
  /** Given for the first page only. */
  coverUrl: string | null
  page: number
  width: string
  pictures: PagePictures
  readsText: boolean
  /** Whether the page is in sight, and not ready beside it for a finger to pull in. */
  isShown: boolean
  /** What lies on the picture. */
  children?: ReactNode
}

export function PagePicture({ issueId, coverUrl, page, width, pictures, readsText, isShown, children }: PagePictureProps) {
  const { smallSrc, src, largeSrc, failure } = usePagePicture(pictures, page)
  const isOnItsWay = !src && !failure
  const rejected = (arrived: string) => ({ onError: () => pictures.reject(arrived) })

  return (
    <Page style={{ width }} data-page={page}>
      {src && <Picture src={src} alt={`Page ${page}`} draggable={false} {...rejected(src)} />}
      {largeSrc && <Picture src={largeSrc} alt="" decoding="async" draggable={false} {...rejected(largeSrc)} />}
      {src && <Tint />}
      {src && children}
      {isOnItsWay && <Blank aria-hidden />}
      {isOnItsWay && coverUrl && <Cover url={coverUrl} />}
      {isOnItsWay && !coverUrl && !smallSrc && isShown && <NamedWait page={page} />}
      {isOnItsWay && smallSrc && (
        <>
          <Picture src={smallSrc} alt="" draggable={false} {...rejected(smallSrc)} />
          <Tint />
        </>
      )}
      {readsText && <PageText issueId={issueId} page={page} />}
    </Page>
  )
}
