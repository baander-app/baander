import { useEffect, useState } from 'react'
import { useLocation, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { NARROW_LAYOUT_QUERY, useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { isGone } from '@/shared/api-client/answers'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import type { IssueDetail } from '../api/types'
import { IssueReader } from '../components/reader/IssueReader'
import { ReaderNotice, UnreadableIssue } from '../components/reader/UnreadableIssue'
import { publicationRoute, READING_HOME } from '../lib/reading-routes'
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

/**
 * The page in the address, which a search result asks for. It goes from the address as soon as the
 * member turns to another page, so that a reload opens the issue where they stopped.
 */
function useAskedPage() {
  const [params, setParams] = useSearchParams()
  const [askedPage] = useState(() => {
    const page = Number(params.get('page'))
    return Number.isSafeInteger(page) && page > 0 ? page : null
  })
  const forgetPage = () => {
    if (params.has('page')) setParams({}, { replace: true })
  }

  return { askedPage, forgetPage }
}

function OpenedIssue({ issueId }: { issueId: string }) {
  const { data: issue, error, isFetching, refetch } = useOpenedIssue(issueId)
  const navigate = useNavigate()
  // Taken once, because a change of the address gives the same entry another key.
  const [{ key }] = useState(useLocation())
  const { askedPage, forgetPage } = useAskedPage()

  const leave = () => {
    // The first entry of a visit has nothing of the application behind it.
    if (key !== 'default') navigate(-1)
    else navigate(issue ? publicationRoute(issue.publication.publicId) : READING_HOME)
  }
  const retry = () => { refetch().catch(() => undefined) }

  if (issue) {
    const pageCount = pagesOf(issue)
    if (pageCount > 0) {
      return (
        <IssueReader
          issue={issue}
          pageCount={pageCount}
          askedPage={askedPage}
          onTurn={forgetPage}
          onLeave={leave}
        />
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

/**
 * Gives the reader the room of the player bar and of the context panel, which can be opened again
 * beside the page, and brings both back afterwards. In a narrow window the panel would cover the page
 * the member returns to, so there it stays closed.
 */
function useRoomOfShell() {
  useEffect(() => {
    const { isOpen, setOpen, setYieldsRoom } = useContextPanelStore.getState()
    setYieldsRoom(true)
    if (isOpen) setOpen(false)

    return () => {
      setYieldsRoom(false)
      if (isOpen && !window.matchMedia(NARROW_LAYOUT_QUERY).matches) useContextPanelStore.setState({ isOpen: true })
    }
  }, [])
}

/** Opens each issue afresh, so that one never shows the page or the zoom of another. */
export function IssueReaderPage() {
  const { issueId = '' } = useParams<{ issueId: string }>()
  useRoomOfShell()

  return <OpenedIssue key={issueId} issueId={issueId} />
}
