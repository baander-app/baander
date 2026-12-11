import { MoviePlayerOverlay, type DiscPopupControls } from './MoviePlayerOverlay'
import type { DetailPlaybackOptions } from './use-video-detail-playback'

interface ActiveVideoOverlayProps {
  active: DetailPlaybackOptions | null
  onClose: () => void
  /** Gives up a Play that has not started, as the viewer closes the player. */
  onLeave?: () => void
  /** Offered while a disc menu's title plays: returns to the disc's menu from the given position. */
  onDiscMenu?: (position: number) => boolean
  /** Offered while a Blu-ray title a disc menu started plays: its pop-up menu over the title. */
  discPopup?: DiscPopupControls
  /** Shown while a disc title plays whose disc menu stopped working. */
  discNotice?: string
}

export function ActiveVideoOverlay({ active, onClose, onLeave, onDiscMenu, discPopup, discNotice }: ActiveVideoOverlayProps) {
  if (!active) return null
  return (
    <MoviePlayerOverlay
      key={active.videoId}
      title={active.title}
      videoId={active.videoId}
      sourceDuration={active.duration ?? undefined}
      startSeconds={active.startSeconds}
      artwork={active.artwork}
      onClose={onClose}
      onLeave={onLeave}
      onDiscMenu={onDiscMenu}
      discPopup={discPopup}
      discNotice={discNotice}
    />
  )
}
