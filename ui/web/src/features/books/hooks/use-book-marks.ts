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
import { useChangeBookMarks } from '../api/marks'
import type { BookMark, BookPlace } from '../api/types'
import { bookMarkName, isBookHighlight, restoring, type BookPassage, type NamedPlace } from '../lib/book-marks'
import { hasBookChanged } from '../lib/refusals'

const NOT_BOOKMARKED = 'The page could not be bookmarked. Try again.'

function tellNote(mark: BookMark | null) {
  toast(mark?.note ? 'The note was saved' : 'The note was removed', { id: NOTE_NOTICE })
}

/** Several marks go together only when the key takes all bookmarks in sight away. */
function removedText(marks: readonly BookMark[]): string {
  return marks.length === 1 ? `The ${bookMarkName(marks[0])} was removed` : `${marks.length} bookmarks were removed`
}

interface OpenBook {
  /** The text whose characters the places count. */
  revision: string | null
  /** That text is not the book's any more, which the reader tells itself. */
  onChanged: () => void
}

/**
 * Changes the member's marks in a book. Notices tell the result, also after the list that asked has closed.
 *
 * @param open given by the reader, which counts places in the text that it has loaded
 */
export function useBookMarkActions(bookId: string, open?: OpenBook) {
  const { mutateAsync: change } = useChangeBookMarks(bookId)
  const tellRefusal = (error: unknown, otherwise: string) => {
    if (open && hasBookChanged(error)) open.onChanged()
    else toast.error(markRefusal(error, otherwise))
  }

  const bringBack = (marks: readonly BookMark[]) => {
    const [first] = marks
    Promise.all(marks.map(mark => change({ ...restoring(mark), revision: open?.revision })))
      .then(() => toast(
        marks.length === 1 ? `The ${bookMarkName(first)} is back` : `${marks.length} bookmarks are back`,
        { id: REMOVED_NOTICE },
      ))
      .catch((error: unknown) => {
        tellRefusal(error, isBookHighlight(first) ? NOT_HIGHLIGHTED : NOT_BOOKMARKED)
      })
  }

  return {
    /** @param onWriteNote answers the notice, which offers to write a note */
    addBookmark: (place: BookPlace, at: NamedPlace, onWriteNote: (mark: BookMark) => void) => {
      toast.dismiss(REMOVED_NOTICE)
      change({ action: 'bookmark', key: `new-${crypto.randomUUID()}`, place, at, revision: open?.revision })
        .then(mark => {
          if (!mark) return
          toast('The page is bookmarked', {
            id: BOOKMARKED_NOTICE,
            duration: NOTICE_MS,
            action: { label: noteLabel(mark), onClick: () => onWriteNote(mark) },
          })
        })
        .catch((error: unknown) => {
          tellRefusal(error, NOT_BOOKMARKED)
        })
    },
    remove: (marks: readonly BookMark[]) => {
      if (marks.length === 0) return
      toast.dismiss(BOOKMARKED_NOTICE)
      Promise.all(marks.map(({ publicId }) => change({ action: 'remove', markId: publicId })))
        .then(() => {
          toast(removedText(marks), {
            id: REMOVED_NOTICE,
            duration: NOTICE_MS,
            action: { label: 'Undo', onClick: () => bringBack(marks) },
          })
        })
        .catch((error: unknown) => {
          const what = marks.length === 1 ? `The ${bookMarkName(marks[0])}` : 'The bookmarks'
          toast.error(markRefusal(error, `${what} could not be removed. Try again.`))
        })
    },
    /** The caller shows why the note was refused, beside its text. */
    saveNote: async (markId: string, note: string) => {
      toast.dismiss(BOOKMARKED_NOTICE)
      tellNote(await change({ action: 'change', markId, note }))
    },
    /** The caller shows why it was refused, and has the words for another try. */
    highlight: async (passage: BookPassage, at: NamedPlace, color: HighlightColor, note?: string) => {
      const mark = await change({
        action: 'highlight',
        key: `new-${crypto.randomUUID()}`,
        passage,
        at,
        color,
        note,
        revision: open?.revision,
      })
      if (mark?.note) tellNote(mark)
    },
    recolor: (markId: string, color: HighlightColor) => {
      change({ action: 'change', markId, color }).catch((error: unknown) => {
        toast.error(markRefusal(error, 'The color could not be changed. Try again.'))
      })
    },
  }
}
