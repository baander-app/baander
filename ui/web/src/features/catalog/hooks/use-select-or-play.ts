import { useCallback, useEffect, useRef, type MouseEvent } from 'react'
import { useContextPanelStore, type SelectedItemType } from '@/features/layout/stores/context-panel-store'

/** How long a first click waits for a second one before it opens the panel. */
const DOUBLE_CLICK_MS = 300

/**
 * A grid card's click shows the item in the context panel, and its double click plays it. Opening the
 * panel narrows the grid and moves the card away from the pointer, so while the panel is closed a
 * mouse click waits until it is certain that no second one follows.
 */
export function useSelectOrPlay(type: SelectedItemType, publicId: string, play: () => void) {
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const timerRef = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

  useEffect(() => () => clearTimeout(timerRef.current), [])

  const onClick = useCallback((event: MouseEvent) => {
    clearTimeout(timerRef.current)
    const select = () => setSelectedItem({ type, publicId })
    // The keyboard's click has no detail.
    if (event.detail === 0 || useContextPanelStore.getState().isOpen) {
      select()
      return
    }
    if (event.detail === 1) timerRef.current = setTimeout(select, DOUBLE_CLICK_MS)
  }, [type, publicId, setSelectedItem])

  const onDoubleClick = useCallback(() => {
    clearTimeout(timerRef.current)
    play()
  }, [play])

  return { onClick, onDoubleClick }
}
