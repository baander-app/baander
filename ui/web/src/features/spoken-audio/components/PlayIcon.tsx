import { Pause, Play } from 'lucide-react'
import { Spinner } from '@/shared/components/ui/spinner'
import type { PlayAction } from '../hooks/use-played-item'

/** Beside the label of a play button: what a press does, or that the item is on its way. */
export function PlayIcon({ action: { label, isStarting }, size }: { action: PlayAction; size: number }) {
  if (isStarting) return <Spinner size={size} />
  const Icon = label === 'Pause' ? Pause : Play

  return <Icon size={size} fill="currentColor" aria-hidden="true" />
}
