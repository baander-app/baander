import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { useCorrectBook } from '../../api/hooks'
import type { BookSummary } from '../../api/types'

/** Takes a book without an author off the review list, for good. */
export function NoAuthorDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const correct = useCorrectBook()

  return (
    <CorrectionDialog
      {...dialog}
      title="Leave without an author"
      description={`“${book.title}” has no author that is known. It leaves this list, and no scan gives it one.`}
      submitLabel="Leave without an author"
      ready
      save={() => correct.mutateAsync({ bookId: book.publicId, correction: { authors: [] } })}
    />
  )
}
