import type { ListeningState } from '../types'
import { isFinished, isStarted } from './listening'

export interface ItemAction {
  label: string
  run: () => void
  disabled?: boolean
}

interface FinishedMark {
  isPending: boolean
  set: (finished: boolean) => void
}

/** A started item can be marked as finished, or as one that was not begun, which forgets the place. */
export function finishedMarkActions(listening: ListeningState, { isPending, set }: FinishedMark): ItemAction[] {
  const action = (label: string, finished: boolean): ItemAction => ({
    label,
    disabled: isPending,
    run: () => set(finished),
  })

  if (isFinished(listening)) return [action('Mark as not finished', false)]
  return [
    action('Mark as finished', true),
    ...(isStarted(listening) ? [action('Mark as not started', false)] : []),
  ]
}
