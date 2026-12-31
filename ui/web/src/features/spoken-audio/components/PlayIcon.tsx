import { Pause, Play } from 'lucide-react'
import { Spinner } from '@/shared/components/ui/spinner'
import type { PlayAction } from '../hooks/use-played-item'

/** The face of a play button without a word: what a press does, or that the item is on its way. */
export function PlayIcon({ action: { label, isStarting }, size }: { action: PlayAction; size: number }) {
  if (isStarting) return <Spinner size={size} />
  const Icon = label === 'Pause' ? Pause : Play

  return <Icon size={size} fill="currentColor" aria-hidden="true" />
}
