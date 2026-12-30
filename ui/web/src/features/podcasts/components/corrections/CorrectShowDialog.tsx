import { useState } from 'react'
import styled from 'styled-components'
import { Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { CorrectionField } from '@/shared/components/corrections/CorrectionField'
import { RetryNotice } from '@/shared/components/load-notices'
import { Textarea } from '@/shared/components/ui/textarea'
import { useAdministeredShow, useCorrectShow } from '../../api/hooks'
import type { Show } from '../../api/types'
import { changedShowFields, showFieldProblems, showFields, type ShowFields } from '../../lib/correction-forms'

const Description = styled(Textarea)`
  min-height: 8rem;
`

export function CorrectShowDialog({ show, ...dialog }: CorrectionProps & { show: Show }) {
  const { data, isLoadingError, refetch } = useAdministeredShow(show.publicId)
  const [entered, setEntered] = useState<Partial<ShowFields>>({})
  const correct = useCorrectShow()
  const stored = data?.data
  const fields = stored && { ...showFields(stored), ...entered }
  const problems = fields ? showFieldProblems(fields) : {}
  const correction = stored && fields ? changedShowFields(stored, fields) : {}
  const field = (name: keyof ShowFields) => ({
    value: fields?.[name] ?? '',
    problem: problems[name],
    onChange: (value: string) => setEntered(current => ({ ...current, [name]: value })),
  })

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct details"
      description="What you change here stays, whatever the files say at the next scan. The files keep what they have."
      submitLabel="Save"
      ready={Object.keys(problems).length === 0 && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ showId: show.publicId, correction })}
    >
      {isLoadingError && <RetryNotice message="The details could not be loaded." retry={refetch} />}
      {!fields && !isLoadingError && <Hint role="status">Loading details…</Hint>}
      {fields && (
        <>
          <CorrectionField label="Title" {...field('title')} />
          <CorrectionField label="Author" {...field('author')} />
          <CorrectionField label="Description" control={Description} {...field('description')} />
        </>
      )}
    </CorrectionDialog>
  )
}
