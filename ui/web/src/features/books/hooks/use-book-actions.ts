import { useNavigate } from 'react-router-dom'
import { useBookLove, useMarkBookRead } from '../api/hooks'
import type { Book } from '../api/types'
import { bookRoute, readBookRoute } from '../lib/book-routes'
import { isBeingRead, isRead } from '../lib/book-state'

export interface BookAction {
  label: string
  run: () => void
  disabled?: boolean
}

/** What a button says that opens a book. */
export function readLabel(book: Pick<Book, 'reading'>): string {
  if (isBeingRead(book.reading)) return 'Continue'

  return isRead(book) ? 'Read again' : 'Read'
}

/** A book in progress can be marked both ways: as read, or as one that was not begun, which forgets the place. */
export function useReadMarkActions(book: Book): BookAction[] {
  const mark = useMarkBookRead()
  const begun = isBeingRead(book.reading)
  const read = isRead(book)
  const action = (label: string, value: boolean): BookAction => ({
    label,
    disabled: mark.isPending,
    run: () => mark.mutate({ bookId: book.publicId, read: value }),
  })
  if (book.state !== 'readable') return []

  return [
    ...(read ? [] : [action('Mark as read', true)]),
    ...(begun || read ? [action(book.reading.readAt === null ? 'Mark as not started' : 'Mark as unread', false)] : []),
  ]
}

/** The menu of a book. One that cannot be opened offers its page alone. */
export function useBookActions(book: Book): BookAction[] {
  const navigate = useNavigate()
  const marks = useReadMarkActions(book)
  const love = useBookLove(book)

  return [
    ...(book.state === 'readable'
      ? [{ label: readLabel(book), run: () => navigate(readBookRoute(book.publicId)) }]
      : []),
    { label: 'About this book', run: () => navigate(bookRoute(book.publicId)) },
    { label: love.label, run: love.toggle, disabled: love.disabled },
    ...marks,
  ]
}
