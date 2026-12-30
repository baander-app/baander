import type { RefObject } from 'react'
import { useNavigate } from 'react-router-dom'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import type { ItemAction } from '@/features/spoken-audio/lib/item-actions'
import type { Show } from '../api/types'
import { SHOW_CORRECTIONS } from '../lib/podcast-corrections'
import { showRoute } from '../lib/podcast-routes'
import { useStartPodcastCorrection } from './podcast-correction-context'

/** The menu of a show. `control` gets the focus back from a correction that was opened there. */
export function useShowActions(show: Show, control: RefObject<HTMLElement | null>): ItemAction[] {
  const navigate = useNavigate()
  const isAdmin = useIsAdmin()
  const start = useStartPodcastCorrection()
  const corrections = isAdmin && start
    ? SHOW_CORRECTIONS.map(({ kind, label }) => ({ label, run: () => start({ kind, show }, control.current) }))
    : []

  return [{ label: 'Open', run: () => navigate(showRoute(show.publicId)) }, ...corrections]
}
