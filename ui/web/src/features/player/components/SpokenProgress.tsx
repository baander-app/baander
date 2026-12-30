import { useState } from 'react'
import { VisuallyHidden } from 'radix-ui'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { chapterAt, type ChapterSpan } from '@/features/session/services/spoken-item'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Slider } from '@/shared/components/ui/slider'
import { useTranslation } from '@/shared/i18n'
import { spokenControls } from '../services/spoken-controls'
import { useSpokenTime } from '../stores/player-time-tracker'
import { useSpokenStore } from '../stores/spoken-store'
import { ProgressRow, TimeLabel, WidePlaceInItem } from './player-bar-styles'
import { RECOVERY_TEXT } from './recovery-text'

function useStatusText(): string | null {
  const { t } = useTranslation()
  const status = useSpokenStore(state => state.status)
  if (status === 'ready') return null

  return status === 'preparing' ? t('player.spoken.preparing') : RECOVERY_TEXT[status]
}

/** Says once what a waiting player shows in place of the time. */
export function SpokenStatusAnnouncer() {
  return <VisuallyHidden.Root role="status" aria-live="polite">{useStatusText()}</VisuallyHidden.Root>
}

/** The slider over the chapter, with the time in the whole item beside it. */
export function SpokenProgress({ item }: { item: SpokenItemResource }) {
  const { t } = useTranslation()
  const time = useSpokenTime()
  const status = useSpokenStore(state => state.status)
  const statusText = useStatusText()
  const [draft, setDraft] = useState<{ chapter: ChapterSpan; value: number } | null>(null)
  const chapter = draft?.chapter ?? chapterAt(item, time)
  const length = chapter.end - chapter.start
  const position = draft?.value ?? Math.min(Math.max(0, time - chapter.start), length)

  return (
    <ProgressRow>
      <TimeLabel>
        {status === 'tap-to-resume'
          ? <Button variant="ghost" size="xs" onClick={() => { spokenControls.setPlaying(true) }}>{statusText}</Button>
          : statusText ?? formatVideoTime(position)}
      </TimeLabel>
      <Slider
        aria-label={t(item.chapters.length > 0 ? 'player.spoken.seekInChapter' : 'player.spoken.seek')}
        aria-valuetext={t('player.spoken.timeOf', { time: formatVideoTime(position), length: formatVideoTime(length) })}
        min={0}
        max={Math.max(1, length)}
        step={1}
        value={[position]}
        onValueChange={([value]) => setDraft({ chapter, value })}
        onValueCommit={([value]) => {
          setDraft(null)
          spokenControls.seek(chapter.start + value)
        }}
        onPointerCancel={() => setDraft(null)}
      />
      <TimeLabel>{formatVideoTime(length)}</TimeLabel>
      {item.chapters.length > 0 && (
        <WidePlaceInItem title={t('player.spoken.wholeTime')}>
          {`${formatVideoTime(chapter.start + position)} / ${formatVideoTime(item.duration)}`}
        </WidePlaceInItem>
      )}
    </ProgressRow>
  )
}
