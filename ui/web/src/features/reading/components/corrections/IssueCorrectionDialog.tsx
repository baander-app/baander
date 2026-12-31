import type { useIssueCorrections } from '../../hooks/use-issue-corrections'
import { CorrectIssueDialog } from './CorrectIssueDialog'
import { CorrectTitleDialog } from './CorrectTitleDialog'
import { JoinIssueDialog } from './JoinIssueDialog'
import { MoveIssueDialog } from './MoveIssueDialog'
import { SeparateCopyDialog } from './SeparateCopyDialog'

export function IssueCorrectionDialog({ corrections }: { corrections: ReturnType<typeof useIssueCorrections> }) {
  const { open, close, restoreFocus } = corrections
  if (open === null) return null
  const dialog = { issue: open.issue, onClose: close, restoreFocus }

  switch (open.kind) {
    case 'correct': return <CorrectIssueDialog {...dialog} />
    case 'title': return <CorrectTitleDialog {...dialog} />
    case 'move': return <MoveIssueDialog {...dialog} />
    case 'join': return <JoinIssueDialog {...dialog} />
    case 'separate': return <SeparateCopyDialog {...dialog} copy={open.copy} />
  }
}
