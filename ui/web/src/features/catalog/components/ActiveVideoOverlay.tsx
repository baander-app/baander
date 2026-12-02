import { MoviePlayerOverlay } from './MoviePlayerOverlay'
import type { DetailPlaybackOptions } from './use-video-detail-playback'

interface ActiveVideoOverlayProps {
  active: DetailPlaybackOptions | null
  onClose: () => void
  /** Offered while a disc menu's title plays: returns to the disc's menu from the given position. */
  onDiscMenu?: (position: number) => boolean
}

export function ActiveVideoOverlay({ active, onClose, onDiscMenu }: ActiveVideoOverlayProps) {
  if (!active) return null
  return (
    <MoviePlayerOverlay
      key={active.videoId}
      title={active.title}
      videoId={active.videoId}
      sourceDuration={active.duration ?? undefined}
      startSeconds={active.startSeconds}
      onClose={onClose}
      onDiscMenu={onDiscMenu}
    />
  )
}
