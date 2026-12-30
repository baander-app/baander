import { ChooseCoverDialog } from '@/features/spoken-audio/components/ChooseCoverDialog'
import type { CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { useChooseBookCover } from '../../api/hooks'
import type { BookSummary } from '../../api/types'
import { BookCover } from '../BookCover'

export function ChooseBookCoverDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const choose = useChooseBookCover()

  return (
    <ChooseCoverDialog
      {...dialog}
      title={book.title}
      coverUrl={book.coverUrl}
      cover={BookCover}
      choose={picture => choose.mutateAsync({ bookId: book.publicId, picture })}
    />
  )
}
