import { toast } from 'sonner'
import {
  BOOKMARKED_NOTICE,
  markRefusal,
  NOT_HIGHLIGHTED,
  NOTE_NOTICE,
  noteLabel,
  NOTICE_MS,
  REMOVED_NOTICE,
} from '@/features/reader/lib/mark-notices'
import type { HighlightColor } from '@/features/reader/lib/marks'
import { useChangeMarks, useIssueMarks } from '../api/marks'
import type { PageMark } from '../api/types'
import { bookmarkOf, isHighlight, markName, type MarkChange, type Passage } from '../lib/page-marks'

const notBookmarked = (page: number) => `Page ${page} could not be bookmarked. Try again.`

/** What brings a removed mark back as it was. A highlight gets another id. */
function restoring(mark: PageMark): MarkChange {
  const { page, note } = mark
  if (!isHighlight(mark)) return { action: 'bookmark', page, note: note ?? undefined }

  return {
    action: 'highlight',
    key: `new-${crypto.randomUUID()}`,
    passage: { page, text: mark.text, lines: mark.lines },
    color: mark.color,
    note: note ?? undefined,
  }
}

/** Changes the member's marks in an issue. Notices tell the result, also after the list that asked has closed. */
export function useMarkActions(issueId: string) {
  const { mutateAsync: change } = useChangeMarks(issueId)
  const tellNote = (mark: PageMark | null) => {
    toast(mark?.note ? 'The note was saved' : 'The note was removed', { id: NOTE_NOTICE })
  }

  const bringBack = (mark: PageMark) => {
    change(restoring(mark))
      .then(() => toast(`Page ${mark.page} is ${isHighlight(mark) ? 'highlighted' : 'bookmarked'}`, { id: REMOVED_NOTICE }))
      .catch((error: unknown) => {
        toast.error(markRefusal(error, isHighlight(mark) ? NOT_HIGHLIGHTED : notBookmarked(mark.page)))
      })
  }

  return {
    /** @param onWriteNote answers the notice, which offers to write a note */
    addBookmark: (page: number, onWriteNote: (page: number) => void) => {
      toast.dismiss(REMOVED_NOTICE)
      change({ action: 'bookmark', page })
        .then(mark => {
          toast(`Page ${page} is bookmarked`, {
            id: BOOKMARKED_NOTICE,
            duration: NOTICE_MS,
            action: { label: noteLabel(mark), onClick: () => onWriteNote(page) },
          })
        })
        .catch((error: unknown) => {
          toast.error(markRefusal(error, notBookmarked(page)))
        })
    },
    remove: (mark: PageMark) => {
      const { page, publicId } = mark
      const name = `The ${markName(mark)}`
      toast.dismiss(BOOKMARKED_NOTICE)
      change(isHighlight(mark) ? { action: 'remove', markId: publicId } : { action: 'unbookmark', page })
        .then(() => {
          toast(`${name} was removed`, {
            id: REMOVED_NOTICE,
            duration: NOTICE_MS,
            action: { label: 'Undo', onClick: () => bringBack(mark) },
          })
        })
        .catch((error: unknown) => {
          toast.error(markRefusal(error, `${name} could not be removed. Try again.`))
        })
    },
    /** The caller shows why the note was refused, beside its text. */
    saveBookmarkNote: async (page: number, note: string) => {
      toast.dismiss(BOOKMARKED_NOTICE)
      tellNote(await change({ action: 'bookmark', page, note }))
    },
    /** As for a bookmark. */
    saveHighlightNote: async (markId: string, note: string) => {
      tellNote(await change({ action: 'change', markId, note }))
    },
    /** The caller shows why it was refused, and has the words for another try. */
    highlight: async (passage: Passage, color: HighlightColor, note?: string) => {
      const mark = await change({ action: 'highlight', key: `new-${crypto.randomUUID()}`, passage, color, note })
      if (mark?.note) tellNote(mark)
    },
    recolor: (markId: string, color: HighlightColor) => {
      change({ action: 'change', markId, color }).catch((error: unknown) => {
        toast.error(markRefusal(error, 'The color could not be changed. Try again.'))
      })
    },
  }
}

/** The member's marks in the open issue. A press shows at once, and a refusal takes it back with its reason. */
export function usePageMarks(issueId: string, onWriteNote: (page: number) => void) {
  const { marks, ...read } = useIssueMarks(issueId)
  const { addBookmark, ...actions } = useMarkActions(issueId)

  return {
    ...read,
    ...actions,
    marks,
    isBookmarked: (page: number) => bookmarkOf(marks, page) !== undefined,
    /** Sets the bookmark of a page, or removes the one that is there. */
    toggleBookmark: (page: number) => {
      const mark = bookmarkOf(marks, page)
      if (mark) actions.remove(mark)
      else addBookmark(page, onWriteNote)
    },
  }
}

export type PageMarks = ReturnType<typeof usePageMarks>
