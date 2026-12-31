import { useState } from 'react'
import type { Publication } from '../api/types'
import { ReadAllDialog, type ReadAllDialogProps } from '../components/ReadAllDialog'

/** Marking all issues of a title as read, with the question before it, which goes when nothing is unread any more. */
export function useReadAll(publication: Publication, restoreFocus: ReadAllDialogProps['restoreFocus']) {
  const [asking, setAsking] = useState(false)
  const hasUnread = publication.unreadCount > 0
  if (asking && !hasUnread) setAsking(false)

  return {
    hasUnread,
    ask: () => setAsking(true),
    dialog: asking && (
      <ReadAllDialog publication={publication} onClose={() => setAsking(false)} restoreFocus={restoreFocus} />
    ),
  }
}
