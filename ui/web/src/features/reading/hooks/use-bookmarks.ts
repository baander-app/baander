import { isAxiosError } from 'axios'
import { toast } from 'sonner'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { useChangeBookmark, useIssueMarks } from '../api/marks'
import type { PageMark } from '../api/types'
import { bookmarkOf } from '../lib/page-marks'

/** The notice of a new bookmark, whose action needs the open reader. */
export const BOOKMARKED_NOTICE = 'reading-bookmarked'

const REMOVED_NOTICE = 'reading-bookmark-removed'
const NOTE_NOTICE = 'reading-bookmark-note'

/** Longer than the default, to leave the time to reach the button. */
const NOTICE_MS = 8000

/** The server's words where it has a reason of its own, such as a full issue. */
export function bookmarkRefusal(error: unknown, otherwise: string): string {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status === 409 || status === 422 ? parseApiError(error, otherwise).message : otherwise
}

/** What the menu of a bookmark offers, in every list of bookmarks. */
export function bookmarkMenu({ note }: PageMark, writeNote: () => void, remove: () => void) {
  return [
    { label: note === null ? 'Add a note' : 'Edit the note', run: writeNote },
    { label: 'Remove the bookmark', run: remove },
  ]
}

/** Changes the member's bookmarks in an issue. Notices tell the result, also after the list that asked has closed. */
export function useBookmarkActions(issueId: string) {
  const { mutateAsync: change } = useChangeBookmark(issueId)

  const bringBack = ({ page, note }: PageMark) => {
    change({ action: 'set', page, note: note ?? undefined }).catch((error: unknown) => {
      toast.error(bookmarkRefusal(error, `The bookmark of page ${page} could not be brought back. Try again.`))
    })
  }

  return {
    /** @param onWriteNote answers the notice, which offers to write a note */
    add: (page: number, onWriteNote: (page: number) => void) => {
      toast.dismiss(REMOVED_NOTICE)
      change({ action: 'set', page })
        .then(mark => {
          toast(`Page ${page} is bookmarked`, {
            id: BOOKMARKED_NOTICE,
            duration: NOTICE_MS,
            action: { label: mark?.note ? 'Edit the note' : 'Add a note', onClick: () => onWriteNote(page) },
          })
        })
        .catch((error: unknown) => {
          toast.error(bookmarkRefusal(error, `Page ${page} could not be bookmarked. Try again.`))
        })
    },
    remove: (mark: PageMark) => {
      const { page } = mark
      toast.dismiss(BOOKMARKED_NOTICE)
      change({ action: 'remove', page })
        .then(() => {
          toast(`The bookmark of page ${page} was removed`, {
            id: REMOVED_NOTICE,
            duration: NOTICE_MS,
            action: { label: 'Undo', onClick: () => bringBack(mark) },
          })
        })
        .catch((error: unknown) => {
          toast.error(bookmarkRefusal(error, `The bookmark of page ${page} could not be removed. Try again.`))
        })
    },
    /** The caller shows why a note was refused, beside its text. */
    saveNote: async (page: number, note: string) => {
      toast.dismiss(BOOKMARKED_NOTICE)
      const mark = await change({ action: 'set', page, note })
      toast(mark?.note ? 'The note was saved' : 'The note was removed', { id: NOTE_NOTICE })
    },
  }
}

/** The member's bookmarks in the open issue. A press shows at once, and a refusal takes it back with its reason. */
export function useBookmarks(issueId: string, onWriteNote: (page: number) => void) {
  const { marks, ...read } = useIssueMarks(issueId)
  const { add, ...actions } = useBookmarkActions(issueId)

  return {
    ...read,
    ...actions,
    marks,
    isBookmarked: (page: number) => bookmarkOf(marks, page) !== undefined,
    /** Sets the bookmark of a page, or removes the one that is there. */
    toggle: (page: number) => {
      const mark = bookmarkOf(marks, page)
      if (mark) actions.remove(mark)
      else add(page, onWriteNote)
    },
  }
}

export type Bookmarks = ReturnType<typeof useBookmarks>
