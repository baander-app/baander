import type { IssueCopy, IssueSummary } from '../api/types'

export type IssueCorrectionKind = 'correct' | 'rename' | 'move' | 'join'

export const ISSUE_CORRECTIONS: { kind: IssueCorrectionKind; label: string }[] = [
  { kind: 'correct', label: 'Correct issue' },
  { kind: 'rename', label: 'Rename title' },
  { kind: 'move', label: 'Move to another title' },
  { kind: 'join', label: 'Join with another issue' },
]

export type OpenCorrection =
  | { kind: IssueCorrectionKind; issue: IssueSummary }
  | { kind: 'separate'; issue: IssueSummary; copy: IssueCopy }
