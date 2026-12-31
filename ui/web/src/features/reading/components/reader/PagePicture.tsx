import type { ReactNode } from 'react'
import { VisuallyHidden } from 'radix-ui'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { issueProblem } from '../../lib/issue-state'
import type { PagePictures } from '../../services/page-pictures'
import { usePagePicture } from '../../services/use-page-pictures'
import { usePageText } from '../../services/use-reader-queries'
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

const Failure = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-lg);
  background-color: var(--color-card);
`

const Reason = styled.p`
  ${textRole('body')}
  margin: 0;
  color: var(--color-destructive);
  text-align: center;
`

/** The page's words, which a picture cannot give to a screen reader. */
function PageText({ issueId, page }: { issueId: string; page: number }) {
  const { data: text } = usePageText(issueId, page)

  return text ? <VisuallyHidden.Root>{text}</VisuallyHidden.Root> : null
}

/** The stored cover, which is there at once, while the server draws the first page. */
function Cover({ url }: { url: string }) {
  const { src } = useImageBlob(url)

  if (!src) return null

  return (
    <>
      <Picture src={src} alt="" draggable={false} />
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
  /** What lies on the picture. */
  children?: ReactNode
}

export function PagePicture({ issueId, coverUrl, page, width, pictures, readsText, children }: PagePictureProps) {
  const { src, largeSrc, failure } = usePagePicture(pictures, page)
  const mayComeBack = failure === 'failed' || failure === 'unavailable'

  return (
    <Page style={{ width }} data-page={page}>
      {src && <Picture src={src} alt={`Page ${page}`} draggable={false} />}
      {largeSrc && <Picture src={largeSrc} alt="" decoding="async" draggable={false} />}
      {src && <Tint />}
      {src && children}
      {failure && (
        <Failure role="alert">
          <Reason>{failure === 'failed' ? 'This page could not be loaded.' : issueProblem(failure)}</Reason>
          {mayComeBack && (
            <Button
              variant="ghost"
              aria-label={`Retry page ${page}`}
              onPointerDown={event => event.stopPropagation()}
              onClick={() => pictures.retry(page)}
            >
              Retry
            </Button>
          )}
        </Failure>
      )}
      {!src && !failure && <Blank aria-hidden />}
      {!src && !failure && coverUrl && <Cover url={coverUrl} />}
      {readsText && <PageText issueId={issueId} page={page} />}
    </Page>
  )
}
