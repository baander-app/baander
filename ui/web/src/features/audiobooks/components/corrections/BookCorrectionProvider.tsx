import type { ReactNode } from 'react'
import { useCorrections } from '@/shared/hooks/use-corrections'
import { BookCorrectionContext } from '../../hooks/book-correction-context'
import type { OpenBookCorrection } from '../../lib/book-corrections'
import { BookCorrectionDialog } from './BookCorrectionDialog'

/** The heading of the page, for a correction that took the card away from which it was opened. */
function pageHeading(): HTMLElement | null {
  const heading = document.querySelector<HTMLElement>('main h1')
  if (heading) heading.tabIndex = -1

  return heading
}

/** Shows the dialogs of the corrections that menus and details of books open. */
export function BookCorrectionProvider({ children }: { children: ReactNode }) {
  const corrections = useCorrections<OpenBookCorrection>(pageHeading)

  return (
    <BookCorrectionContext value={corrections.start}>
      {children}
      <BookCorrectionDialog corrections={corrections} />
    </BookCorrectionContext>
  )
}
