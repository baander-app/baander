import { Pause, Play } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import type { PlayAction } from '../hooks/use-played-item'

export function PlayButton({ action: { label, run } }: { action: PlayAction }) {
  const Icon = label === 'Pause' ? Pause : Play

  return (
    <Button onClick={run}>
      <Icon size={14} fill="currentColor" aria-hidden="true" />
      {label}
    </Button>
  )
}
