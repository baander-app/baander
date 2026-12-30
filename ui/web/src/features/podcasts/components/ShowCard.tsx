import { useRef } from 'react'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { Card, CardLine, CardLink, CardText, CoverButton, NamesLine } from '@/shared/components/media-cards'
import { useOpenByKey } from '@/shared/hooks/use-open-by-key'
import { ContentText } from '@/shared/typography'
import type { Show } from '../api/types'
import { useShowActions } from '../hooks/use-show-actions'
import { episodeCountText } from '../lib/episode-text'
import { showRoute } from '../lib/podcast-routes'
import { PodcastCover } from './PodcastCover'

/** A show among others: a click previews it, Enter opens it. */
export function ShowCard({ show }: { show: Show }) {
  const { publicId, title, author, episodeCount, coverUrl } = show
  const cover = useRef<HTMLButtonElement>(null)
  const openByKey = useOpenByKey(showRoute(publicId))
  const actions = useShowActions(show, cover)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'podcast-show' && state.selectedId === publicId)

  return (
    <VideoContextActions actions={actions}>
      <Card data-selected={selected} aria-label={title}>
        <CoverButton
          ref={cover}
          type="button"
          aria-label={`Preview ${title}`}
          aria-pressed={selected}
          onClick={() => select(publicId, 'podcast-show')}
          onKeyDown={openByKey}
        >
          <PodcastCover source={coverUrl} />
        </CoverButton>
        <CardText>
          <CardLink to={showRoute(publicId)}>
            <ContentText text={title} textRole="body-sm" />
          </CardLink>
          {author && <NamesLine><ContentText text={author} textRole="caption" /></NamesLine>}
          <CardLine>{episodeCountText(episodeCount)}</CardLine>
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
