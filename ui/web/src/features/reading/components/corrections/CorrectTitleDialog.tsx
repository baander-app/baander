import { useId, useState } from 'react'
import { Choice, Choices } from '@/shared/components/corrections/Choices'
import { Field } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import { useCorrectPublication, type TitleCorrection } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'

export function CorrectTitleDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const { publication } = issue
  const group = useId()
  const [title, setTitle] = useState(publication.title)
  const [rightToLeft, setRightToLeft] = useState(publication.rightToLeft)
  const correct = useCorrectPublication()
  const entered = title.trim()
  const correction: TitleCorrection = {
    ...(entered === publication.title ? {} : { title: entered }),
    ...(rightToLeft === publication.rightToLeft ? {} : { rightToLeft }),
  }

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct title"
      description="The title and the direction count for all its issues. The files keep their names, and a scan does not change this back."
      submitLabel="Save"
      ready={entered !== '' && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ publicationId: publication.publicId, correction })}
    >
      <Field>
        Title
        <Input value={title} onChange={event => setTitle(event.target.value)} />
      </Field>
      <Choices legend="Reading direction">
        <Choice name={group} chosen={!rightToLeft} onChoose={() => setRightToLeft(false)}>Left to right</Choice>
        <Choice name={group} chosen={rightToLeft} onChoose={() => setRightToLeft(true)}>Right to left</Choice>
      </Choices>
    </CorrectionDialog>
  )
}
