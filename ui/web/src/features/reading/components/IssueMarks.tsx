import { Navigate } from 'react-router-dom'
import styled from 'styled-components'
import { MarkRow, PlaceBehindName } from '@/features/reader/components/MarkRow'
import { MarksOfMember, type MarkNoteProps } from '@/features/reader/components/MarksOfMember'
import { NoteDialog } from '@/features/reader/components/NoteDialog'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { NamesLine } from '@/shared/components/media-cards'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useReadingMarks } from '../api/marks'
import type { MarkInIssue } from '../api/types'
import { useMarkActions } from '../hooks/use-page-marks'
import { issueFullName, issueLabel } from '../lib/issue-label'
import { isHighlight, markLabel, markName, NO_BOOKMARKS_YET, saysNothing } from '../lib/page-marks'
import { issuePageRoute } from '../lib/reading-routes'
import { IssueName } from './IssueName'
import { PageCover } from './PageCover'

const MARKS_PER_PAGE = 50

const Cover = styled(PrintedCover)`
  border-radius: var(--radius-sm);
`

/** Tells a bookmark without a note from the others of its issue. */
const PageAsCover = styled(PageCover)`
  border-radius: var(--radius-sm);
`

function PlaceInIssue({ mark: { page, issue } }: { mark: MarkInIssue }) {
  const { title } = issue.publication
  const { name, story } = issueLabel(issue)
  if (name === title) return <NamesLine>Page {page}</NamesLine>
  if (story !== 'name') return <NamesLine>{`${name}, page ${page}`}</NamesLine>

  return <PlaceBehindName name={<IssueName issue={issue} textRole="caption" />}>{`,\u00a0page ${page}`}</PlaceBehindName>
}

function IssueMarkRow({ mark, onWriteNote }: { mark: MarkInIssue; onWriteNote: () => void }) {
  const { page, publicId, issue } = mark
  const { remove } = useMarkActions(issue.publicId)
  const fullName = issueFullName(issue)

  return (
    <MarkRow
      mark={mark}
      name={`${markName(mark)} in ${fullName}`}
      route={issuePageRoute(issue.publicId, { page, markId: isHighlight(mark) ? publicId : undefined })}
      label={isHighlight(mark) ? `${fullName}, ${markLabel(mark)}` : undefined}
      cover={saysNothing(mark) ? <PageAsCover issueId={issue.publicId} page={page} /> : <Cover source={issue.coverUrl} />}
      title={issue.publication.title}
      place={<PlaceInIssue mark={mark} />}
      onWriteNote={onWriteNote}
      onRemove={() => remove(mark)}
    />
  )
}

function IssueMarkNote({ mark, ...dialog }: MarkNoteProps<MarkInIssue>) {
  const { page, publicId, note, issue } = mark
  const { saveBookmarkNote, saveHighlightNote } = useMarkActions(issue.publicId)
  const save = (text: string) => isHighlight(mark) ? saveHighlightNote(publicId, text) : saveBookmarkNote(page, text)

  return <NoteDialog title={`Page ${page}`} note={note ?? ''} passage={mark.text} save={save} {...dialog} />
}

/** The member's bookmarks and highlights in all issues. */
export function IssueMarks({ query, onEmpty }: { query: string; onEmpty: () => void }) {
  const { page, changePage, beyond } = usePageParam()
  const { meta, ...listed } = useReadingMarks({
    page,
    limit: MARKS_PER_PAGE,
    ...(query === '' ? {} : { q: query }),
  })
  const outside = beyond(meta)
  if (outside) return <Navigate to={outside} replace />

  return (
    <MarksOfMember
      {...listed}
      meta={meta}
      emptyText={query === '' ? NO_BOOKMARKS_YET : 'No bookmark or highlight has these words.'}
      onPage={changePage}
      renderRow={(mark, writeNote) => <IssueMarkRow mark={mark} onWriteNote={writeNote} />}
      Note={IssueMarkNote}
      onEmpty={onEmpty}
    />
  )
}
