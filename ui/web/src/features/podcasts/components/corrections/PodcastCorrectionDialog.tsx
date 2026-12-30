import { ChooseCoverDialog } from '@/features/spoken-audio/components/ChooseCoverDialog'
import type { CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import type { useCorrections } from '@/shared/hooks/use-corrections'
import { useChooseShowCover } from '../../api/hooks'
import type { Show } from '../../api/types'
import type { OpenPodcastCorrection } from '../../lib/podcast-corrections'
import { PodcastCover } from '../PodcastCover'
import { CorrectEpisodeDialog } from './CorrectEpisodeDialog'
import { CorrectShowDialog } from './CorrectShowDialog'

function ChooseShowCoverDialog({ show, ...dialog }: CorrectionProps & { show: Show }) {
  const choose = useChooseShowCover()

  return (
    <ChooseCoverDialog
      {...dialog}
      title={show.title}
      coverUrl={show.coverUrl}
      cover={PodcastCover}
      choose={picture => choose.mutateAsync({ showId: show.publicId, picture })}
    />
  )
}

export function PodcastCorrectionDialog({ corrections }: { corrections: ReturnType<typeof useCorrections<OpenPodcastCorrection>> }) {
  const { open, close, restoreFocus } = corrections
  if (open === null) return null
  const dialog = { onClose: close, restoreFocus }

  switch (open.kind) {
    case 'show': return <CorrectShowDialog {...dialog} show={open.show} />
    case 'show-cover': return <ChooseShowCoverDialog {...dialog} show={open.show} />
    case 'episode': return <CorrectEpisodeDialog {...dialog} episode={open.episode} />
  }
}
