import { useEffect, useState } from 'react'
import styled from 'styled-components'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import { useChooseBookCover } from '../../api/hooks'
import type { BookSummary } from '../../api/types'
import { BookCover } from '../BookCover'

const Preview = styled(BookCover)`
  justify-self: center;
  width: min(100%, 14rem);
  border-radius: var(--radius-lg);
`

const PictureInput = styled(Input)`
  height: auto;
`

interface ChosenPicture {
  file: File
  address: string
}

export function ChooseCoverDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const [picture, setPicture] = useState<ChosenPicture | null>(null)
  const choose = useChooseBookCover()

  useEffect(() => () => {
    if (picture) URL.revokeObjectURL(picture.address)
  }, [picture])

  function show(file: File | undefined) {
    setPicture(file ? { file, address: URL.createObjectURL(file) } : null)
  }

  return (
    <CorrectionDialog
      {...dialog}
      title="Choose cover"
      description={`“${book.title}” keeps this cover, whatever pictures the files have at the next scan.`}
      submitLabel="Save cover"
      ready={picture !== null}
      save={() => picture ? choose.mutateAsync({ bookId: book.publicId, picture: picture.file }) : Promise.resolve()}
    >
      <Preview source={picture?.address ?? book.coverUrl} />
      <Field>
        Picture
        <PictureInput
          type="file"
          accept="image/jpeg,image/png,image/webp"
          onChange={event => show(event.target.files?.[0])}
        />
      </Field>
      <Hint>A JPEG, PNG or WebP picture of at most 10 MB.</Hint>
    </CorrectionDialog>
  )
}
