import type { ReactNode } from 'react'
import { pageHeading, useCorrections } from '@/shared/hooks/use-corrections'
import { BookCorrectionContext } from '../../hooks/book-correction-context'
import type { OpenBookCorrection } from '../../lib/book-corrections'
import { BookCorrectionDialog } from './BookCorrectionDialog'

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
