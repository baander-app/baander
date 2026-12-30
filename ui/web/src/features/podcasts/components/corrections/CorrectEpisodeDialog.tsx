import { useState } from 'react'
import styled from 'styled-components'
import { Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { CorrectionField } from '@/shared/components/corrections/CorrectionField'
import { RetryNotice } from '@/shared/components/load-notices'
import { Textarea } from '@/shared/components/ui/textarea'
import { useAdministeredEpisode, useCorrectEpisode } from '../../api/hooks'
import type { EpisodeSummary } from '../../api/types'
import {
  changedEpisodeFields,
  episodeFieldProblems,
  episodeFields,
  type EpisodeFields,
} from '../../lib/correction-forms'
import { dateDoubt, episodeFullName } from '../../lib/episode-text'

const Row = styled.div`
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--space-sm);
`

const Description = styled(Textarea)`
  min-height: 8rem;
`

export function CorrectEpisodeDialog({ episode, ...dialog }: CorrectionProps & { episode: EpisodeSummary }) {
  const { data, isLoadingError, refetch } = useAdministeredEpisode(episode.publicId)
  const [entered, setEntered] = useState<Partial<EpisodeFields>>({})
  const correct = useCorrectEpisode()
  const stored = data?.data
  const fields = stored && { ...episodeFields(stored), ...entered }
  const problems = stored && fields ? episodeFieldProblems(stored, fields) : {}
  const correction = stored && fields ? changedEpisodeFields(stored, fields) : {}
  const doubt = stored && fields?.date === '' ? dateDoubt(stored) : null
  const field = (name: keyof EpisodeFields) => ({
    value: fields?.[name] ?? '',
    problem: problems[name],
    onChange: (value: string) => setEntered(current => ({ ...current, [name]: value })),
  })

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct episode"
      description={`${episodeFullName(episode)}. What you change here stays, whatever the file says at the next scan.`}
      submitLabel="Save"
      ready={Object.keys(problems).length === 0 && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ episodeId: episode.publicId, correction })}
    >
      {isLoadingError && <RetryNotice message="The details could not be loaded." retry={refetch} />}
      {!fields && !isLoadingError && <Hint role="status">Loading details…</Hint>}
      {fields && (
        <>
          <CorrectionField label="Title" {...field('title')} />
          <Row>
            <CorrectionField label="Date" type="date" {...field('date')} />
            <CorrectionField label="Season" inputMode="numeric" {...field('season')} />
            <CorrectionField label="Number" inputMode="numeric" {...field('number')} />
          </Row>
          {doubt && <Hint>{doubt}</Hint>}
          <CorrectionField label="Notes" control={Description} {...field('description')} />
        </>
      )}
    </CorrectionDialog>
  )
}
