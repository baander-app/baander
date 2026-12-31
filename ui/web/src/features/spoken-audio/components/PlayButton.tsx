import { Button } from '@/shared/components/ui/button'
import { Spinner } from '@/shared/components/ui/spinner'
import type { PlayAction } from '../hooks/use-played-item'

export function PlayButton({ action }: { action: PlayAction }) {
  return (
    <Button aria-busy={action.isStarting} onClick={action.run}>
      {action.isStarting && <Spinner size={14} />}
      {action.label}
    </Button>
  )
}
