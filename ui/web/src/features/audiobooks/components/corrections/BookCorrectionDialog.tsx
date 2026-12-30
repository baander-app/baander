import type { useCorrections } from '@/shared/hooks/use-corrections'
import type { OpenBookCorrection } from '../../lib/book-corrections'
import { ChooseBookCoverDialog } from './ChooseBookCoverDialog'
import { CorrectBookDialog } from './CorrectBookDialog'
import { JoinBooksDialog } from './JoinBooksDialog'
import { NoAuthorDialog } from './NoAuthorDialog'
import { SplitBookDialog } from './SplitBookDialog'

export function BookCorrectionDialog({ corrections }: { corrections: ReturnType<typeof useCorrections<OpenBookCorrection>> }) {
  const { open, close, restoreFocus } = corrections
  if (open === null) return null
  const dialog = { book: open.book, onClose: close, restoreFocus }

  switch (open.kind) {
    case 'correct': return <CorrectBookDialog {...dialog} />
    case 'cover': return <ChooseBookCoverDialog {...dialog} />
    case 'join': return <JoinBooksDialog {...dialog} />
    case 'split': return <SplitBookDialog {...dialog} />
    case 'no-author': return <NoAuthorDialog {...dialog} />
  }
}
