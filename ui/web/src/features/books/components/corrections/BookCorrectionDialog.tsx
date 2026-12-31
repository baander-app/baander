import type { useCorrections } from '@/shared/hooks/use-corrections'
import type { OpenBookCorrection } from '../../lib/book-corrections'
import { CorrectBookDialog } from './CorrectBookDialog'
import { JoinBooksDialog } from './JoinBooksDialog'
import { KeepApartDialog, NoAuthorDialog, SeparateFileDialog } from './SmallCorrectionDialogs'

interface BookCorrectionDialogProps {
  corrections: ReturnType<typeof useCorrections<OpenBookCorrection>>
}

export function BookCorrectionDialog({ corrections }: BookCorrectionDialogProps) {
  const { open, close, restoreFocus } = corrections
  if (open === null) return null
  const dialog = { onClose: close, restoreFocus }

  switch (open.kind) {
    case 'correct': return <CorrectBookDialog {...dialog} book={open.book} />
    case 'join': return <JoinBooksDialog {...dialog} book={open.book} other={open.other} />
    case 'separate': return <SeparateFileDialog {...dialog} book={open.book} file={open.file} />
    case 'no-author': return <NoAuthorDialog {...dialog} book={open.book} />
    case 'keep-apart': return <KeepApartDialog {...dialog} book={open.book} other={open.other} />
  }
}
