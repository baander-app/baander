import { useParams } from 'react-router-dom'
import styled from 'styled-components'
import { ReaderNotice } from '@/features/reader/components/ReaderNotice'
import { ReaderRoom, type RoomOfReader } from '@/features/reader/components/ReaderRoom'
import { useOpenedAddress } from '@/features/reader/hooks/use-opened-address'
import { isGone } from '@/shared/api-client/answers'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import type { IssueDetail } from '../api/types'
import { IssueReader } from '../components/reader/IssueReader'
import { PageLanguage } from '../components/reader/page-language'
import { UnreadableIssue } from '../components/reader/UnreadableIssue'
import type { AskedPlace } from '../components/reader/use-sought'
import { issueFullName } from '../lib/issue-label'
import { issueRoute, publicationRoute, READING_HOME } from '../lib/reading-routes'
import { useOpenedIssue } from '../services/use-reader-queries'

const Opening = styled.div`
  display: flex;
  height: 100%;
  align-items: center;
  justify-content: center;
`

/** An upright A4 page, since the issue's own sizes are not known yet. */
const OpeningPage = styled(Skeleton)`
  width: auto;
  max-width: 100%;
  height: 100%;
  max-height: 100%;
  aspect-ratio: 210 / 297;
  border-radius: 0;
`

function pagesOf({ state, pageCount, pageSizes }: IssueDetail): number {
  return state === 'readable' ? pageCount ?? pageSizes.length : 0
}

function askedPlace(params: URLSearchParams): AskedPlace | null {
  const page = Number(params.get('page'))

  return Number.isSafeInteger(page) && page > 0 ? { page, markId: params.get('mark') } : null
}

function OpenedIssue({ issueId, full, onSwitchFull }: RoomOfReader & { issueId: string }) {
  const { data: issue, error, isFetching, refetch } = useOpenedIssue(issueId)
  useDocumentTitle(issue && issueFullName(issue))
  const { asked, forgetPlace, searched, search, openInPlace, ...address } = useOpenedAddress(['page', 'mark'], askedPlace)

  const leave = () => address.leave(issue ? publicationRoute(issue.publication.publicId) : READING_HOME)
  const retry = () => { refetch().catch(() => undefined) }

  if (issue) {
    const pageCount = pagesOf(issue)
    if (pageCount > 0) {
      return (
        <PageLanguage value={issue.publication.language}>
          <IssueReader
            issue={issue}
            pageCount={pageCount}
            asked={asked}
            searched={searched}
            onSearch={search}
            full={full}
            onSwitchFull={onSwitchFull}
            onTurn={forgetPlace}
            onLeave={leave}
            onOpenIssue={nextId => openInPlace(issueRoute(nextId))}
            onOpenTitle={() => openInPlace(publicationRoute(issue.publication.publicId))}
          />
        </PageLanguage>
      )
    }

    return <UnreadableIssue issue={issue} retrying={isFetching} onRetry={retry} onLeave={leave} />
  }

  if (error) {
    return (
      <ReaderNotice reason={isGone(error) ? 'This issue is not in your libraries.' : 'The issue could not be loaded.'}>
        {!isGone(error) && <Button variant="secondary" disabled={isFetching} onClick={retry}>Retry</Button>}
        <Button variant="ghost" onClick={leave}>Back</Button>
      </ReaderNotice>
    )
  }

  return (
    <Opening role="status" aria-label="Opening the issue…">
      <OpeningPage aria-hidden />
    </Opening>
  )
}

/** Opens each issue afresh, so that one never shows the page or the zoom of another. */
export function IssueReaderPage() {
  const { issueId = '' } = useParams<{ issueId: string }>()

  return (
    <ReaderRoom>
      {room => <OpenedIssue key={issueId} issueId={issueId} {...room} />}
    </ReaderRoom>
  )
}
