import { useState } from 'react'
import { notifyManager, type UseMutationResult } from '@tanstack/react-query'

/**
 * The state of a switch whose change is a request, and the function for a press. It shows the last press at once: the
 * mutation reports its `variables` a task later, so a quick second press would turn the old state once more.
 */
export function usePressedChoice(
  stored: boolean,
  { mutate }: Pick<UseMutationResult<unknown, Error, boolean>, 'mutate'>,
): [isOn: boolean, press: (next: boolean) => void] {
  const [pressed, setPressed] = useState<boolean | null>(null)

  const press = (next: boolean) => {
    setPressed(next)
    // In the same queue as the new choice in the cache, which would otherwise show a moment too late.
    mutate(next, { onSettled: () => notifyManager.schedule(() => setPressed(null)) })
  }

  return [pressed ?? stored, press]
}
