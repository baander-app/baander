import type { RefObject } from 'react'
import { useNavigate } from 'react-router-dom'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { useItemPlayAction, type PlayAction } from '@/features/spoken-audio/hooks/use-played-item'
import { finishedMarkActions, type ItemAction } from '@/features/spoken-audio/lib/item-actions'
import { useMarkEpisodeFinished } from '../api/hooks'
import type { Episode } from '../api/types'
import { EPISODE_CORRECTION } from '../lib/podcast-corrections'
import { episodeRoute, showRoute } from '../lib/podcast-routes'
import { playEpisode } from '../services/play-episode'
import { useStartPodcastCorrection } from './podcast-correction-context'

export function useEpisodePlayAction(episode: Episode): PlayAction {
  return useItemPlayAction(episode, () => playEpisode(episode.publicId))
}

export function useFinishedMarkActions({ publicId, listening }: Episode): ItemAction[] {
  const mark = useMarkEpisodeFinished()

  return finishedMarkActions(listening, {
    isPending: mark.isPending,
    set: finished => mark.mutate({ episodeId: publicId, finished }),
  })
}

/** The menu of an episode. `control` gets the focus back from a correction that was opened there. */
export function useEpisodeActions(episode: Episode, control: RefObject<HTMLElement | null>): ItemAction[] {
  const navigate = useNavigate()
  const play = useEpisodePlayAction(episode)
  const marks = useFinishedMarkActions(episode)
  const isAdmin = useIsAdmin()
  const start = useStartPodcastCorrection()
  const corrections = isAdmin && start
    ? [{ label: EPISODE_CORRECTION, run: () => start({ kind: 'episode', episode }, control.current) }]
    : []

  return [
    play,
    { label: 'Open', run: () => navigate(episodeRoute(episode.publicId)) },
    { label: 'Open show', run: () => navigate(showRoute(episode.show.publicId)) },
    ...marks,
    ...corrections,
  ]
}
