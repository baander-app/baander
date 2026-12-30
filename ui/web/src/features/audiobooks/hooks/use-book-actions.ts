import type { RefObject } from 'react'
import { useNavigate } from 'react-router-dom'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { useMarkBookFinished } from '../api/hooks'
import type { Audiobook } from '../api/types'
import { bookRoute } from '../lib/audiobook-routes'
import { BOOK_CORRECTIONS } from '../lib/book-corrections'
import { isFinished, isStarted } from '../lib/listening'
import { playAudiobook } from '../services/play-audiobook'
import { useStartBookCorrection } from './book-correction-context'

export interface BookAction {
  label: string
  run: () => void
  disabled?: boolean
}

export function playLabel({ listening }: Pick<Audiobook, 'listening'>): string {
  return isStarted(listening) ? 'Continue' : 'Play'
}

/** A started book can be marked as finished, or as one that was not begun, which forgets the place. */
export function useFinishedMarkActions({ publicId, listening }: Audiobook): BookAction[] {
  const mark = useMarkBookFinished()
  const finished = isFinished(listening)
  const action = (label: string, value: boolean): BookAction => ({
    label,
    disabled: mark.isPending,
    run: () => mark.mutate({ bookId: publicId, finished: value }),
  })

  if (finished) return [action('Mark as not finished', false)]
  return [
    action('Mark as finished', true),
    ...(isStarted(listening) ? [action('Mark as not started', false)] : []),
  ]
}

/** The menu of a book. `control` gets the focus back from a correction that was opened there. */
export function useBookActions(book: Audiobook, control: RefObject<HTMLElement | null>): BookAction[] {
  const navigate = useNavigate()
  const marks = useFinishedMarkActions(book)
  const isAdmin = useIsAdmin()
  const start = useStartBookCorrection()
  const corrections = isAdmin && start
    ? BOOK_CORRECTIONS.map(({ kind, label }) => ({ label, run: () => start({ kind, book }, control.current) }))
    : []

  return [
    { label: playLabel(book), run: () => playAudiobook(book.publicId) },
    { label: 'Open', run: () => navigate(bookRoute(book.publicId)) },
    ...marks,
    ...corrections,
  ]
}
