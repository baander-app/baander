import { useRef, useState } from 'react'
import { Link, Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { VideoActionMenu } from '@/features/catalog/components/VideoActionMenu'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardLine, NamesLine } from '@/shared/components/media-cards'
import { Page, PageHeader, PageMessage, PageTitle } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SearchForm } from '@/shared/components/search-form'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { focusVisibleRing } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useReadingMarks } from '../api/marks'
import type { MarkInIssue } from '../api/types'
import { IssueCover } from '../components/IssueCover'
import { IssueName } from '../components/IssueName'
import { MarkLines } from '../components/MarkLines'
import { NoteDialog } from '../components/reader/NoteDialog'
import { Line } from '../components/search/line-style'
import { useFocusAfterRemoval } from '../hooks/use-focus-after-removal'
import { markMenu, useMarkActions } from '../hooks/use-page-marks'
import { issueFullName, issueLabel } from '../lib/issue-label'
import { isHighlight, markLabel, markName, NO_BOOKMARKS_YET } from '../lib/page-marks'
import { issuePageRoute } from '../lib/reading-routes'
import { MAX_QUERY_LENGTH } from '../lib/search-text'

const MARKS_PER_PAGE = 50

const Marks = styled.ul`
  display: grid;
  gap: 2px;
  max-width: 60rem;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;

  &[hidden] { display: none; }
`

const MarkLink = styled(Link)`
  display: grid;
  flex: 1;
  grid-template-columns: 2.5rem minmax(0, 1fr);
  gap: var(--space-md);
  align-items: center;
  padding: var(--space-sm);
  border-radius: var(--radius-md);
  color: var(--color-foreground);
  text-decoration: none;
  ${focusVisibleRing}

  &:hover { background-color: var(--color-hover); }
  &:hover :is(${CardLine}, ${NamesLine}, ${Line}) { color: var(--color-state-muted-foreground); }
`

const Cover = styled(IssueCover)`
  border-radius: var(--radius-sm);
`

const Names = styled.span`
  display: grid;
  min-width: 0;
`

const Title = styled(ContentText)`
  overflow: hidden;
  font-weight: 500;
  text-overflow: ellipsis;
  white-space: nowrap;
`

/** Only the story is cut where the line is too short, and not the page behind it. */
const PlaceInStory = styled(NamesLine)`
  display: flex;
  gap: 0;

  > :last-child { flex: none; }
`

const Story = styled.span`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
`

const Results = styled.div`
  display: grid;
  gap: var(--space-lg);
`

const LoadingMark = styled(Skeleton)`
  width: 100%;
  height: 4.5rem;
  border-radius: var(--radius-md);
`

interface MarkRowProps {
  mark: MarkInIssue
  onWriteNote: () => void
}

function MarkRow({ mark, onWriteNote }: MarkRowProps) {
  const { page, publicId, issue } = mark
  const { remove } = useMarkActions(issue.publicId)
  const fullName = issueFullName(issue)
  const { title } = issue.publication
  const { name, story } = issueLabel(issue)
  const place = name === title ? `Page ${page}` : `${name}, page ${page}`

  return (
    <VideoActionMenu
      label={`Actions for the ${markName(mark)} in ${fullName}`}
      actions={markMenu(mark, onWriteNote, () => remove(mark))}
    >
      <MarkLink
        to={issuePageRoute(issue.publicId, { page, markId: isHighlight(mark) ? publicId : undefined })}
        aria-label={isHighlight(mark) ? `${fullName}, ${markLabel(mark)}` : undefined}
      >
        <Cover source={issue.coverUrl} />
        <Names>
          <Title text={title} textRole="body" />
          {story === 'name' && name !== title
            ? (
              <PlaceInStory>
                <Story><IssueName issue={issue} textRole="caption" /></Story>
                <span>{`,\u00a0page ${page}`}</span>
              </PlaceInStory>
            )
            : <NamesLine>{place}</NamesLine>}
          <MarkLines mark={mark} />
        </Names>
      </MarkLink>
    </VideoActionMenu>
  )
}

interface MarkNoteProps {
  mark: MarkInIssue
  onClose: () => void
  restoreFocus: () => void
}

function MarkNote({ mark, ...dialog }: MarkNoteProps) {
  const { page, publicId, note, issue } = mark
  const { saveBookmarkNote, saveHighlightNote } = useMarkActions(issue.publicId)
  const save = (text: string) => isHighlight(mark) ? saveHighlightNote(publicId, text) : saveBookmarkNote(page, text)

  return <NoteDialog page={page} note={note ?? ''} save={save} {...dialog} />
}

function MarkRows({ marks, onEmpty }: { marks: readonly MarkInIssue[]; onEmpty: () => void }) {
  const list = useRef<HTMLUListElement>(null)
  const [noted, setNoted] = useState<MarkInIssue | null>(null)
  /** @param row the selector of a list item */
  const focusRow = (row: string) => {
    const link = list.current?.querySelector<HTMLElement>(`${row} a`)
    if (link) link.focus()
    else onEmpty()
  }
  useFocusAfterRemoval(marks.map(({ publicId }) => publicId), index => focusRow(`li:nth-child(${index + 1})`))

  return (
    <>
      <Marks ref={list} hidden={marks.length === 0}>
        {marks.map(mark => (
          <li key={mark.publicId} data-mark={mark.publicId}>
            <MarkRow mark={mark} onWriteNote={() => setNoted(mark)} />
          </li>
        ))}
      </Marks>
      {noted && (
        <MarkNote
          key={noted.publicId}
          mark={noted}
          onClose={() => setNoted(null)}
          restoreFocus={() => focusRow(`[data-mark="${noted.publicId}"]`)}
        />
      )}
    </>
  )
}

/** The member's bookmarks and highlights in all issues, the last changed first. */
export function ReadingMarksPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const heading = useRef<HTMLHeadingElement>(null)
  const query = params.get('q') ?? ''
  const { marks, meta, isPending, isLoadingError, refetch } = useReadingMarks({
    page,
    limit: MARKS_PER_PAGE,
    ...(query === '' ? {} : { q: query }),
  })
  const outside = beyond(meta)

  function renderMarks() {
    if (isPending) {
      return (
        <Marks as="div" role="status" aria-label="Loading the bookmarks">
          {[0, 1, 2, 3].map(index => <LoadingMark key={index} />)}
        </Marks>
      )
    }
    if (isLoadingError) return <RetryNotice message="The bookmarks could not be loaded." retry={refetch} />

    return (
      <Results>
        {marks.length === 0 && (
          <PageMessage role="status">
            {query === '' ? NO_BOOKMARKS_YET : 'No bookmark or highlight has these words.'}
          </PageMessage>
        )}
        <MarkRows marks={marks} onEmpty={() => heading.current?.focus()} />
        {meta && <Pager label="Pages of bookmarks" meta={meta} onPage={changePage} />}
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <Page>
      <PageHeader>
        <PageTitle ref={heading} tabIndex={-1}>Bookmarks</PageTitle>
        <SearchForm
          label="Search your bookmarks"
          field="Words in your notes and highlights"
          query={query}
          maxLength={MAX_QUERY_LENGTH}
          onSearch={words => setParams(words === '' ? {} : { q: words })}
        />
      </PageHeader>
      {renderMarks()}
    </Page>
  )
}
