import { useEffect, useState } from 'react'
import { useLocation, useNavigate, useParams, useSearchParams, type Location } from 'react-router-dom'
import styled from 'styled-components'
import { NARROW_LAYOUT_QUERY, useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { isGone } from '@/shared/api-client/answers'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import type { IssueDetail } from '../api/types'
import { IssueReader } from '../components/reader/IssueReader'
import type { AskedPlace } from '../components/reader/use-sought'
import { ReaderNotice, UnreadableIssue } from '../components/reader/UnreadableIssue'
import { useFullWindow } from '../components/reader/use-full-window'
import { issueRoute, publicationRoute, READING_HOME } from '../lib/reading-routes'
import { useOpenedIssue } from '../services/use-reader-queries'

/** The room of the reader. It covers the application in full screen, also while the next issue opens. */
const Room = styled.div`
  height: 100%;

  &[data-full] {
    position: fixed;
    inset: 0;
    z-index: 40;
    height: auto;
    background-color: var(--color-background);
  }
`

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

/** What the entry of the history keeps when another address takes its place. */
interface OpenedEntry {
  /** Whether nothing of the application lies behind it. */
  startsVisit: boolean
}

function openedEntry({ key, state }: Location): OpenedEntry {
  return { startsVisit: key === 'default' || (state as OpenedEntry | null)?.startsVisit === true }
}

/**
 * What the address asks for. The place goes from it as soon as the member turns to another page, so that
 * a reload opens the issue where they stopped. The searched words stay, with the finds that they mark.
 */
function useAskedPlace(entry: OpenedEntry) {
  const [params, setParams] = useSearchParams()
  const [asked] = useState((): AskedPlace | null => {
    const page = Number(params.get('page'))
    return Number.isSafeInteger(page) && page > 0 ? { page, markId: params.get('mark') } : null
  })
  const replace = (changes: Record<string, string>) => {
    const next = new URLSearchParams(params)
    for (const [name, value] of Object.entries(changes)) {
      if (value === '') next.delete(name)
      else next.set(name, value)
    }
    setParams(next, { replace: true, state: entry })
  }

  return {
    asked,
    forgetPlace: () => { if (params.has('page')) replace({ page: '', mark: '' }) },
    searched: params.get('q') ?? '',
    search: (words: string) => replace({ q: words }),
  }
}

interface OpenedIssueProps {
  issueId: string
  full: boolean
  onSwitchFull: (full: boolean) => void
}

function OpenedIssue({ issueId, full, onSwitchFull }: OpenedIssueProps) {
  const { data: issue, error, isFetching, refetch } = useOpenedIssue(issueId)
  const navigate = useNavigate()
  const location = useLocation()
  // Taken once, because a change of the address gives the same entry another key.
  const [entry] = useState(() => openedEntry(location))
  const { asked, forgetPlace, searched, search } = useAskedPlace(entry)

  const leave = () => {
    if (!entry.startsVisit) navigate(-1)
    else navigate(issue ? publicationRoute(issue.publication.publicId) : READING_HOME)
  }
  const openInPlace = (nextId: string) => navigate(issueRoute(nextId), { replace: true, state: entry })
  const retry = () => { refetch().catch(() => undefined) }

  if (issue) {
    const pageCount = pagesOf(issue)
    if (pageCount > 0) {
      return (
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
          onOpenIssue={openInPlace}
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
  const { full, setFullWindow } = useFullWindow()
  useRoomOfShell()

  return (
    <Room data-full={full || undefined}>
      <OpenedIssue key={issueId} issueId={issueId} full={full} onSwitchFull={setFullWindow} />
    </Room>
  )
}
