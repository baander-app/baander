import { useEffect, useState, type ComponentType } from 'react'
import styled from 'styled-components'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import type { CoverProps } from './SpokenCover'

const Preview = styled.div`
  justify-self: center;
  width: min(100%, 14rem);
  overflow: hidden;
  border-radius: var(--radius-lg);
`

const PictureInput = styled(Input)`
  height: auto;
`

interface ChosenPicture {
  file: File
  address: string
}

interface ChooseCoverDialogProps extends CorrectionProps {
  /** The name of the book or the show. */
  title: string
  coverUrl: string | null
  cover: ComponentType<CoverProps>
  choose: (picture: File) => Promise<unknown>
}

export function ChooseCoverDialog({ title, coverUrl, cover: Cover, choose, ...dialog }: ChooseCoverDialogProps) {
  const [picture, setPicture] = useState<ChosenPicture | null>(null)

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
      description={`“${title}” keeps this cover, whatever pictures the files have at the next scan.`}
      submitLabel="Save cover"
      ready={picture !== null}
      save={() => picture ? choose(picture.file) : Promise.resolve()}
    >
      <Preview><Cover source={picture?.address ?? coverUrl} /></Preview>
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
