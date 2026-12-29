import type { useIssueCorrections } from '../../hooks/use-issue-corrections'
import { CorrectIssueDialog } from './CorrectIssueDialog'
import { JoinIssueDialog } from './JoinIssueDialog'
import { MoveIssueDialog } from './MoveIssueDialog'
import { RenameTitleDialog } from './RenameTitleDialog'
import { SeparateCopyDialog } from './SeparateCopyDialog'

/** The dialog of the correction that is open, if any. */
export function IssueCorrectionDialog({ corrections }: { corrections: ReturnType<typeof useIssueCorrections> }) {
  const { open, close, restoreFocus } = corrections
  if (open === null) return null
  const dialog = { issue: open.issue, onClose: close, restoreFocus }

  switch (open.kind) {
    case 'correct': return <CorrectIssueDialog {...dialog} />
    case 'rename': return <RenameTitleDialog {...dialog} />
    case 'move': return <MoveIssueDialog {...dialog} />
    case 'join': return <JoinIssueDialog {...dialog} />
    case 'separate': return <SeparateCopyDialog {...dialog} copy={open.copy} />
  }
}
