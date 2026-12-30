import type { RefObject } from 'react'
import { useNavigate } from 'react-router-dom'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { finishedMarkActions, type ItemAction } from '@/features/spoken-audio/lib/item-actions'
import { useMarkBookFinished } from '../api/hooks'
import type { Audiobook } from '../api/types'
import { bookRoute } from '../lib/audiobook-routes'
import { BOOK_CORRECTIONS } from '../lib/book-corrections'
import { useStartBookCorrection } from './book-correction-context'
import { usePlayAction } from './use-played-book'

export function useFinishedMarkActions({ publicId, listening }: Audiobook): ItemAction[] {
  const mark = useMarkBookFinished()

  return finishedMarkActions(listening, {
    isPending: mark.isPending,
    set: finished => mark.mutate({ bookId: publicId, finished }),
  })
}

/** The menu of a book. `control` gets the focus back from a correction that was opened there. */
export function useBookActions(book: Audiobook, control: RefObject<HTMLElement | null>): ItemAction[] {
  const navigate = useNavigate()
  const play = usePlayAction(book)
  const marks = useFinishedMarkActions(book)
  const isAdmin = useIsAdmin()
  const start = useStartBookCorrection()
  const corrections = isAdmin && start
    ? BOOK_CORRECTIONS.map(({ kind, label }) => ({ label, run: () => start({ kind, book }, control.current) }))
    : []

  return [
    play,
    { label: 'Open', run: () => navigate(bookRoute(book.publicId)) },
    ...marks,
    ...corrections,
  ]
}
