import { useState } from 'react'
import { Field } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import { useRenamePublication } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'

export function RenameTitleDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const { publication } = issue
  const [title, setTitle] = useState(publication.title)
  const rename = useRenamePublication()
  const entered = title.trim()

  return (
    <CorrectionDialog
      {...dialog}
      title="Rename title"
      description="All issues of this title take the new name. The files keep theirs, and a scan does not change it back."
      submitLabel="Rename"
      ready={entered !== '' && entered !== publication.title}
      save={() => rename.mutateAsync({ publicationId: publication.publicId, title: entered })}
    >
      <Field>
        Title
        <Input value={title} onChange={event => setTitle(event.target.value)} />
      </Field>
    </CorrectionDialog>
  )
}
