import { useEffect, useId, useState } from 'react'
import { Input } from '@/shared/components/ui/input'
import { ContentText } from '@/shared/typography'
import { useCorrectIssue, usePublications } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'
import { issueFullName } from '../../lib/issue-label'
import { issueCountText } from '../../lib/issue-state'
import { ReadingFailure } from '../ReadingNotices'
import { Choice, Choices } from './Choices'
import { Field, Hint } from './correction-styles'
import { CorrectionDialog, type CorrectionProps } from './CorrectionDialog'

const NEW_TITLE = 'new'
const SEARCH_DELAY_MS = 200

function useSettled(value: string): string {
  const [settled, setSettled] = useState(value)
  useEffect(() => {
    const timer = setTimeout(() => setSettled(value), SEARCH_DELAY_MS)
    return () => clearTimeout(timer)
  }, [value])

  return settled
}

export function MoveIssueDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const group = useId()
  const [entered, setEntered] = useState('')
  const [target, setTarget] = useState<string | null>(null)
  const name = entered.trim()
  const query = useSettled(name)
  const move = useCorrectIssue()
  const titles = usePublications({
    page: 1,
    limit: 20,
    library: issue.libraryPublicId,
    ...(query === '' ? {} : { q: query }),
  })
  const others = titles.data?.data.filter(({ publicId }) => publicId !== issue.publication.publicId) ?? []
  const toNewTitle = target === NEW_TITLE && name !== ''
  const known = others.find(({ publicId }) => publicId === target)

  function find(value: string) {
    setEntered(value)
    setTarget(null)
  }

  return (
    <CorrectionDialog
      {...dialog}
      title="Move to another title"
      description={`${issueFullName(issue)} moves to the title you choose, in the same library.`}
      submitLabel="Move issue"
      ready={toNewTitle || known !== undefined}
      save={() => move.mutateAsync({
        issueId: issue.publicId,
        correction: known ? { publication: known.publicId } : { newPublicationTitle: name },
      })}
    >
      <Field>
        Find a title, or enter a new one
        <Input value={entered} onChange={event => find(event.target.value)} />
      </Field>
      {titles.isLoadingError && <ReadingFailure message="Titles could not be loaded." retry={titles.refetch} />}
      <Choices legend="Move to">
        {others.map(({ publicId, title, issueCount }) => (
          <Choice
            key={publicId}
            name={group}
            chosen={target === publicId}
            detail={issueCountText(issueCount)}
            onChoose={() => setTarget(publicId)}
          >
            <ContentText text={title} textRole="body-sm" />
          </Choice>
        ))}
        {name !== '' && (
          <Choice name={group} chosen={target === NEW_TITLE} detail="New title" onChoose={() => setTarget(NEW_TITLE)}>
            <ContentText text={name} textRole="body-sm" />
          </Choice>
        )}
        {titles.isPending && <Hint role="status">Loading titles…</Hint>}
        {titles.data && others.length === 0 && name === '' && <Hint>This library has no other title yet.</Hint>}
      </Choices>
    </CorrectionDialog>
  )
}
