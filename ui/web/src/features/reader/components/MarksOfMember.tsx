import { useRef, useState, type ComponentType, type ReactNode } from 'react'
import styled from 'styled-components'
import type { PageResponse } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Pager } from '@/shared/components/pager'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useFocusAfterRemoval } from '../hooks/use-focus-after-removal'
import type { MemberMark } from '../lib/marks'
import type { WordsByPointer } from '../lib/no-marks-yet'
import { NoteDrafts } from '../lib/note-drafts'
import { NoMarksYet } from './NoMarksYet'

const Marks = styled.ul`
  display: grid;
  gap: 2px;
  max-width: 60rem;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;

  &[hidden] { display: none; }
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

export interface MarkNoteProps<Mark> {
  mark: Mark
  draftKey: string
  onClose: () => void
  restoreFocus: () => void
}

interface MarkRowsProps<Mark extends MemberMark> {
  marks: readonly Mark[]
  renderRow: (mark: Mark, writeNote: () => void) => ReactNode
  /** The dialog of a mark's note. */
  Note: ComponentType<MarkNoteProps<Mark>>
  /** Takes the focus when the last row has gone. */
  onEmpty: () => void
}

function MarkRows<Mark extends MemberMark>({ marks, renderRow, Note, onEmpty }: MarkRowsProps<Mark>) {
  const list = useRef<HTMLUListElement>(null)
  const [noted, setNoted] = useState<Mark | null>(null)
  const [drafts] = useState(() => new Map<string, string>())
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
          <li key={mark.publicId} data-mark={mark.publicId}>{renderRow(mark, () => setNoted(mark))}</li>
        ))}
      </Marks>
      {noted && (
        <NoteDrafts value={drafts}>
          <Note
            key={noted.publicId}
            mark={noted}
            draftKey={noted.publicId}
            onClose={() => setNoted(null)}
            restoreFocus={() => focusRow(`[data-mark="${noted.publicId}"]`)}
          />
        </NoteDrafts>
      )}
    </>
  )
}

interface MarksOfMemberProps<Mark extends MemberMark> extends MarkRowsProps<Mark> {
  meta: PageResponse<unknown>['meta'] | undefined
  isPending: boolean
  isLoadingError: boolean
  refetch: () => unknown
  /** Stands in the place of the list while it is empty. */
  emptyText: string | WordsByPointer
  onPage: (page: number) => void
}

/** The member's bookmarks and highlights in all issues or books, the last changed first. */
export function MarksOfMember<Mark extends MemberMark>({
  meta,
  isPending,
  isLoadingError,
  refetch,
  emptyText,
  onPage,
  ...rows
}: MarksOfMemberProps<Mark>) {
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
      {rows.marks.length === 0 && <NoMarksYet words={emptyText} />}
      <MarkRows {...rows} />
      {meta && <Pager label="Pages of bookmarks" meta={meta} onPage={onPage} />}
    </Results>
  )
}
