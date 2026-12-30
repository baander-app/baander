import styled from 'styled-components'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { textRole } from '@/shared/theme'
import { useSeparateCopy } from '../../api/hooks'
import type { IssueCopy, IssueSummary } from '../../api/types'
import { issueFullName } from '../../lib/issue-label'

const Path = styled.p`
  ${textRole('mono-sm')}
  margin: 0;
  overflow-wrap: anywhere;
`

export function SeparateCopyDialog({ issue, copy, ...dialog }: CorrectionProps & { issue: IssueSummary; copy: IssueCopy }) {
  const separate = useSeparateCopy()

  return (
    <CorrectionDialog
      {...dialog}
      title="Separate copy"
      description={`This file becomes an issue of its own, beside ${issueFullName(issue)}.`}
      submitLabel="Separate copy"
      ready
      save={() => separate.mutateAsync({ issueId: issue.publicId, copyId: copy.publicId })}
    >
      <Path>{copy.path}</Path>
    </CorrectionDialog>
  )
}
