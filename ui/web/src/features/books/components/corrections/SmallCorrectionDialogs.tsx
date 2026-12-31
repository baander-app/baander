import styled from 'styled-components'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { textRole } from '@/shared/theme'
import { useCorrectBook, useSeparateBookFile } from '../../api/hooks'
import type { Book, BookFile } from '../../api/types'

const Path = styled.p`
  ${textRole('mono-sm')}
  margin: 0;
  overflow-wrap: anywhere;
`

export function SeparateFileDialog({ book, file, ...dialog }: CorrectionProps & { book: Book; file: BookFile }) {
  const separate = useSeparateBookFile()

  return (
    <CorrectionDialog
      {...dialog}
      title="Separate file"
      description={`This file becomes a book of its own, beside “${book.title}”.`}
      submitLabel="Separate file"
      ready
      save={() => separate.mutateAsync({ bookId: book.publicId, fileId: file.publicId })}
    >
      <Path>{file.path}</Path>
    </CorrectionDialog>
  )
}

/** Takes a book without an author off the review list, for good. */
export function NoAuthorDialog({ book, ...dialog }: CorrectionProps & { book: Book }) {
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

/** Takes two books that name the same edition off the review list. The title it has is confirmed by that. */
export function KeepApartDialog({ book, other, ...dialog }: CorrectionProps & { book: Book; other: Book }) {
  const correct = useCorrectBook()

  return (
    <CorrectionDialog
      {...dialog}
      title="Keep both books"
      description={`“${book.title}” and “${other.title}” name the same edition and differ in their text. Both stay, and this one leaves the list.`}
      submitLabel="Keep both"
      ready
      save={() => correct.mutateAsync({ bookId: book.publicId, correction: { title: book.title } })}
    />
  )
}
