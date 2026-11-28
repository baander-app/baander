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
  const { correct } = useIntroSeason(library, season)
  const startSeconds = Number(start)
  const endSeconds = Number(end)
  const valid = noIntro || (
    start.trim() !== '' && end.trim() !== ''
    && Number.isFinite(startSeconds) && Number.isFinite(endSeconds)
    && startSeconds >= 0 && endSeconds > startSeconds
  )

  function save() {
    correct.mutate({
      placement: placement.placementEpisodeId,
      correction: noIntro ? { noIntro: true } : { noIntro: false, startSeconds, endSeconds },
    }, {
      onSuccess: onClose,
      onError: () => {
        setStart(placement.startSeconds?.toString() ?? '')
        setEnd(placement.endSeconds?.toString() ?? '')
        setNoIntro(placement.noIntro)
      },
    })
  }

  return (
    <Dialog open onOpenChange={open => {
      if (!open && !correct.isPending) {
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
          <IntroHint>{introStatus(placement)}</IntroHint>
          <IntroLabel>
            <Checkbox
              checked={noIntro}
              disabled={correct.isPending}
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
            disabled={noIntro || correct.isPending}
            onChange={event => setStart(event.target.value)}
          />
          <IntroLabel htmlFor={`${id}-end`}>End in file seconds</IntroLabel>
          <Input
            id={`${id}-end`}
            type="number"
            min="0"
            step="any"
            value={end}
            disabled={noIntro || correct.isPending}
            onChange={event => setEnd(event.target.value)}
          />
          {!valid && <IntroHint>Enter an end after the start, or mark this edition as having no intro.</IntroHint>}
          {correct.isError && <IntroError role="alert">{parseApiError(correct.error, 'Could not save the intro. The saved values are shown; try again.').message}</IntroError>}
          <IntroRow>
            <Button variant="outline" disabled={correct.isPending} onClick={onClose}>Cancel</Button>
            <Button disabled={!valid || correct.isPending} onClick={save}>{correct.isPending ? 'Saving…' : 'Save intro'}</Button>
          </IntroRow>
        </IntroStack>
      </DialogContent>
    </Dialog>
  )
}
