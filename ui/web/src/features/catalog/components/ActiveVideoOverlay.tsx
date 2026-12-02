import { MoviePlayerOverlay, type DiscPopupControls } from './MoviePlayerOverlay'
import type { DetailPlaybackOptions } from './use-video-detail-playback'

interface ActiveVideoOverlayProps {
  active: DetailPlaybackOptions | null
  onClose: () => void
  /** Offered while a disc menu's title plays: returns to the disc's menu from the given position. */
  onDiscMenu?: (position: number) => boolean
  /** Offered while a Blu-ray title a disc menu started plays: its pop-up menu over the title. */
  discPopup?: DiscPopupControls
  /** Shown while a disc title plays whose disc menu stopped working. */
  discNotice?: string
}

export function ActiveVideoOverlay({ active, onClose, onDiscMenu, discPopup, discNotice }: ActiveVideoOverlayProps) {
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
      discPopup={discPopup}
      discNotice={discNotice}
    />
  )
}
