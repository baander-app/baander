import { useRef } from 'react'
import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import { useReadAllIssues } from '../api/hooks'
import type { Publication } from '../api/types'
import { readAllQuestion } from '../lib/issue-state'

export interface ReadAllDialogProps {
  publication: Publication
  onClose: () => void
  /** @param agreed whether the issues are being marked, which takes a button away that is there for unread issues */
  restoreFocus: (agreed: boolean) => void
}

/** Asks before all issues of a title are marked as read, and says how many places go with that. */
export function ReadAllDialog({ publication, onClose, restoreFocus }: ReadAllDialogProps) {
  const { mutate: readAll } = useReadAllIssues(publication.publicId)
  const agreed = useRef(false)
  const { question, loss } = readAllQuestion(publication)

  const confirm = () => {
    agreed.current = true
    readAll()
    onClose()
  }

  return (
    <ConfirmDialog
      open
      title={question}
      description={loss}
      confirmLabel="Mark as read"
      onConfirm={confirm}
      onCancel={onClose}
      restoreFocus={() => restoreFocus(agreed.current)}
    />
  )
}
