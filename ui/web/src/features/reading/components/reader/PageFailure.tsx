import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { issueProblem } from '../../lib/issue-state'
import type { PagePictures } from '../../services/page-pictures'
import type { PictureFailure } from '../../services/picture-line'
import { usePagePicture } from '../../services/use-page-pictures'

const Place = styled.div`
  position: absolute;
  inset: 0;
  display: flex;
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

interface PageFailureProps {
  pictures: PagePictures
  /** One page, or a pair of which neither came. */
  pages: readonly number[]
  failure: PictureFailure
  /** Whether the pages are in sight, and not ready beside them for a finger to pull in. */
  isShown: boolean
}

/** Why some pages are missing, in their place, with another try for all of them. */
function PageFailure({ pictures, pages, failure, isShown }: PageFailureProps) {
  const isPair = pages.length > 1
  const reason = isPair ? 'These pages could not be loaded.' : 'This page could not be loaded.'

  return (
    <Place role={isShown ? 'alert' : undefined}>
      <Reason>{failure === 'failed' ? reason : issueProblem(failure)}</Reason>
      {(failure === 'failed' || failure === 'unavailable') && (
        <Button
          variant="ghost"
          aria-label={isPair ? `Retry pages ${pages.join(' and ')}` : `Retry page ${pages[0]}`}
          onPointerDown={event => event.stopPropagation()}
          onClick={() => pages.forEach(page => pictures.retry(page))}
        >
          Retry
        </Button>
      )}
    </Place>
  )
}

interface FailuresProps extends Pick<PageFailureProps, 'pictures' | 'pages' | 'isShown'> {
  /** The share of the sheet that each page has. */
  shares: readonly number[]
  rightToLeft: boolean
}

/** The failures on a sheet. A pair that did not come says so once. */
export function PageFailures({ pictures, pages, isShown, shares, rightToLeft }: FailuresProps) {
  const first = usePagePicture(pictures, pages[0]).failure
  const second = usePagePicture(pictures, pages[1] ?? pages[0]).failure
  if (first && second && pages.length > 1) return <PageFailure {...{ pictures, pages, isShown }} failure={first} />
  const at = first ? 0 : 1
  const failure = first ?? second
  if (!failure) return null
  const isAtLeft = (at === 0) !== rightToLeft

  return (
    <div style={{ position: 'absolute', top: 0, bottom: 0, [isAtLeft || pages.length === 1 ? 'left' : 'right']: 0, width: `${100 * shares[at]}%` }}>
      <PageFailure {...{ pictures, isShown, failure }} pages={[pages[at]]} />
    </div>
  )
}
