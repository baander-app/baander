import { Button } from '@/shared/components/ui/button'
import type { PlayAction } from '../hooks/use-played-item'
import { PlayIcon } from './PlayIcon'

export function PlayButton({ action }: { action: PlayAction }) {
  return (
    <Button aria-busy={action.isStarting} onClick={action.run}>
      <PlayIcon action={action} size={14} />
      {action.label}
    </Button>
  )
}
