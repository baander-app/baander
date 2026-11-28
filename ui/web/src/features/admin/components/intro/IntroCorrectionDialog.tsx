import { useId, useState } from 'react'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import { Checkbox } from '@/shared/components/ui/checkbox'
import { Input } from '@/shared/components/ui/input'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { ContentText } from '@/shared/typography'
import type { IntroPlacement } from '../../api/intro-admin-api'
import { useIntroSeason } from '../../hooks/use-intro-admin'
import { introStatus } from './intro-status'
import { IntroError, IntroHint, IntroLabel, IntroRow, IntroStack } from './intro-styles'

type Props = {
  library: string
  season: string
  placement: IntroPlacement
  onClose: () => void
}

export function IntroCorrectionDialog({ library, season, placement, onClose }: Props) {
  const id = useId()
  const [start, setStart] = useState(placement.startSeconds?.toString() ?? '')
  const [end, setEnd] = useState(placement.endSeconds?.toString() ?? '')
  const [noIntro, setNoIntro] = useState(placement.noIntro)
  const [savedPlacement, setSavedPlacement] = useState(placement)
  const [restoring, setRestoring] = useState(false)
  const [restoreError, setRestoreError] = useState<'unavailable' | 'removed' | null>(null)
  const { correct, placements } = useIntroSeason(library, season)
  const busy = correct.isPending || restoring
  const editingDisabled = busy || restoreError !== null
  const startSeconds = Number(start)
  const endSeconds = Number(end)
  const valid = noIntro || (
    start.trim() !== '' && end.trim() !== ''
    && Number.isFinite(startSeconds) && Number.isFinite(endSeconds)
    && startSeconds >= 0 && endSeconds > startSeconds
  )

  async function restorePersisted() {
    setRestoring(true)
    setRestoreError(null)
    try {
      const refreshed = await placements.refetch({ throwOnError: true })
      const current = refreshed.data?.episodes.find(item =>
        item.placementId === placement.placementId && item.episodeId === placement.episodeId,
      )
      if (!current) {
        setRestoreError('removed')
        return
      }
      setSavedPlacement(current)
      setStart(current.startSeconds?.toString() ?? '')
      setEnd(current.endSeconds?.toString() ?? '')
      setNoIntro(current.noIntro)
    } catch {
      setRestoreError('unavailable')
    } finally {
      setRestoring(false)
    }
  }

  function save() {
    correct.mutate({
      episode: placement.episodeId,
      placement: placement.placementId,
      correction: noIntro ? { noIntro: true } : { noIntro: false, startSeconds, endSeconds },
    }, {
      onSuccess: onClose,
      onError: restorePersisted,
    })
  }

  return (
    <Dialog open onOpenChange={open => {
      if (!open && !busy) {
        onClose()
      }
    }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Edit intro</DialogTitle>
          <DialogDescription>Changes apply only to this episode and file edition. They stay in place after analysis runs again.</DialogDescription>
        </DialogHeader>
        <IntroStack>
          <ContentText textRole="body" text={placement.episodeTitle} />
          <IntroHint>{placement.filePath}</IntroHint>
          <IntroHint>{introStatus(savedPlacement)}</IntroHint>
          <IntroLabel>
            <Checkbox
              checked={noIntro}
              disabled={editingDisabled}
              onCheckedChange={value => setNoIntro(value === true)}
            />
            No intro in this edition
          </IntroLabel>
          <IntroLabel htmlFor={`${id}-start`}>Start in file seconds</IntroLabel>
          <Input
            id={`${id}-start`}
            type="number"
            min="0"
            step="any"
            value={start}
            disabled={noIntro || editingDisabled}
            onChange={event => setStart(event.target.value)}
          />
          <IntroLabel htmlFor={`${id}-end`}>End in file seconds</IntroLabel>
          <Input
            id={`${id}-end`}
            type="number"
            min="0"
            step="any"
            value={end}
            disabled={noIntro || editingDisabled}
            onChange={event => setEnd(event.target.value)}
          />
          {!valid && <IntroHint>Enter an end after the start, or mark this edition as having no intro.</IntroHint>}
          {restoring && <IntroHint role="status">Reloading the saved intro…</IntroHint>}
          {restoreError === 'removed' && (
            <IntroError role="alert">This episode is no longer linked to that file edition. Close the editor and refresh the season.</IntroError>
          )}
          {restoreError === 'unavailable' && (
            <>
              <IntroError role="alert">Could not reload the saved intro. Retry before editing.</IntroError>
              <Button variant="ghost" onClick={restorePersisted}>Retry saved intro</Button>
            </>
          )}
          {correct.isError && !restoring && restoreError === null && (
            <IntroError role="alert">{parseApiError(correct.error, 'Could not save the intro. The saved values were reloaded; try again.').message}</IntroError>
          )}
          <IntroRow>
            <Button variant="outline" disabled={busy} onClick={onClose}>Cancel</Button>
            <Button disabled={!valid || editingDisabled} onClick={save}>{correct.isPending ? 'Saving…' : 'Save intro'}</Button>
          </IntroRow>
        </IntroStack>
      </DialogContent>
    </Dialog>
  )
}
