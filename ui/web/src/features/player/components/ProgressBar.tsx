import { useState } from 'react'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { Slider } from '@/shared/components/ui/slider'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useCurrentTime } from '@/features/player/stores/player-time-tracker'
import { PlaybackClock } from './PlaybackRecoveryStatus'
import { ProgressRow, TimeLabel } from './player-bar-styles'

export function ProgressBar() {
  const currentTime = useCurrentTime()
  const [draft, setDraft] = useState<number | null>(null)
  const duration = usePlayerStore((s) => s.duration)
  const trackLength = usePlayerStore((s) => s.currentTrack?.duration ?? 0)
  const seekTo = usePlayerStore((s) => s.seekTo)
  const canSeek = Number.isFinite(duration) && duration > 0
  // The media reports no length before it has loaded, and a progressive transcode never does.
  const length = canSeek ? duration : trackLength
  const position = length > 0 && Number.isFinite(currentTime)
    ? Math.max(0, Math.min(currentTime, length))
    : 0

  return (
    <ProgressRow>
      <TimeLabel>
        {draft === null ? <PlaybackClock format={formatVideoTime} /> : formatVideoTime(draft)}
      </TimeLabel>
      <Slider
        aria-label="Seek"
        min={0}
        max={length > 0 ? length : 1}
        step={1}
        value={[draft ?? position]}
        disabled={!canSeek}
        onValueChange={([value]) => setDraft(value)}
        onValueCommit={([value]) => {
          setDraft(null)
          if (canSeek) seekTo(value)
        }}
        onPointerCancel={() => setDraft(null)}
      />
      <TimeLabel>{formatVideoTime(length)}</TimeLabel>
    </ProgressRow>
  )
}
