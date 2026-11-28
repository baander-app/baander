import { useId, useState } from 'react'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import type { LibraryType } from '@/features/library/api/library-api'
import { Button } from '@/shared/components/ui/button'
import { Checkbox } from '@/shared/components/ui/checkbox'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { textRole } from '@/shared/theme'
import { useIntroSettings } from '../../hooks/use-intro-admin'
import { IntroSeasonPanel } from './IntroSeasonPanel'
import { IntroError, IntroHint, IntroLabel, IntroStack, IntroText } from './intro-styles'

const Heading = styled.h2`
  margin: 0;
  ${textRole('label')}
`

type Props = {
  libraryId: string
  libraryType: LibraryType
}

export function IntroAnalysisPanel({ libraryId, libraryType }: Props) {
  const admin = useIsAdmin()
  if (!admin || libraryType !== 'tv_show') {
    return null
  }
  return <IntroSettings key={libraryId} library={libraryId} />
}

function IntroSettings({ library }: { library: string }) {
  const headingId = useId()
  const selectId = useId()
  const { settings, save } = useIntroSettings(library)
  const [selectedSeason, setSelectedSeason] = useState('')
  const seasons = settings.data?.seasons ?? []
  const season = seasons.some(item => item.seasonId === selectedSeason)
    ? selectedSeason : seasons[0]?.seasonId ?? ''

  return (
    <section aria-labelledby={headingId}>
      <IntroStack>
        <Heading id={headingId}>TV intros</Heading>
        <IntroHint>Analysis finds intros in this library. Manual corrections apply to the selected file edition and survive future analysis.</IntroHint>
        {settings.isPending && <Skeleton aria-label="Loading intro settings" style={{ height: '4rem' }} />}
        {settings.isError && (
          <div role="alert">
            <IntroError>{parseApiError(settings.error, 'Could not load intro settings. Try again.').message}</IntroError>
            <Button variant="ghost" onClick={() => settings.refetch()}>Retry intro settings</Button>
          </div>
        )}
        {settings.data && (
          <>
            <IntroLabel>
              <Checkbox
                checked={settings.data.enabled}
                disabled={save.isPending}
                onCheckedChange={checked => save.mutate(checked === true)}
              />
              Analyze intros in this library
            </IntroLabel>
            <IntroHint>Enabling analysis queues existing seasons. Disabling it stops new analysis and keeps saved intros.</IntroHint>
            {save.isPending && <IntroText role="status">Saving analysis setting…</IntroText>}
            {save.isError && (
              <IntroError role="alert">
                {parseApiError(save.error, 'Could not save the analysis setting. Try again.').message}
              </IntroError>
            )}
            {seasons.length === 0 ? (
              <IntroHint>No seasons in this library.</IntroHint>
            ) : (
              <>
                <IntroLabel htmlFor={selectId}>Season</IntroLabel>
                <Select value={season} onValueChange={setSelectedSeason}>
                  <SelectTrigger id={selectId}>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {seasons.map(item => (
                      <SelectItem key={item.seasonId} value={item.seasonId}>
                        {item.seriesTitle} · Season {item.seasonNumber}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <IntroSeasonPanel
                  key={season}
                  library={library}
                  season={season}
                  enabled={settings.data.enabled && !save.isPending}
                />
              </>
            )}
          </>
        )}
      </IntroStack>
    </section>
  )
}
