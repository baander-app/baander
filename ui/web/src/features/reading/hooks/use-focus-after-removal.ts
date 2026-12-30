import { useEffect, useEffectEvent, useRef } from 'react'

/** Leads the focus on when the entry of a list that had it was removed. `focusAt` gets the place of that entry, where the next one is now. */
export function useFocusAfterRemoval(entries: readonly string[], focusAt: (index: number) => void): void {
  const before = useRef(entries)
  const leadOn = useEffectEvent(focusAt)
  const names = entries.join()

  useEffect(() => {
    const now = names === '' ? [] : names.split(',')
    const removed = before.current.findIndex(entry => !now.includes(entry))
    const isShorter = now.length < before.current.length
    before.current = now
    if (isShorter && document.activeElement === document.body) leadOn(removed)
  }, [names])
}
