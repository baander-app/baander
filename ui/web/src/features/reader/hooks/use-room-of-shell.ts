import { useEffect } from 'react'
import { NARROW_LAYOUT_QUERY, useContextPanelStore } from '@/features/layout/stores/context-panel-store'

/**
 * Gives the reader the room of the player bar and of the context panel, which can be opened again
 * beside the page, and brings both back afterwards. In a narrow window the panel would cover the page
 * the member returns to, so there it stays closed. While the reader covers the application, the
 * navigation behind it takes no focus.
 */
export function useRoomOfShell(covers: boolean): void {
  useEffect(() => {
    const { isOpen, setOpen, setYieldsRoom } = useContextPanelStore.getState()
    setYieldsRoom(true)
    if (isOpen) setOpen(false)

    return () => {
      setYieldsRoom(false)
      if (isOpen && !window.matchMedia(NARROW_LAYOUT_QUERY).matches) useContextPanelStore.setState({ isOpen: true })
    }
  }, [])

  useEffect(() => {
    const { setIsCovered } = useContextPanelStore.getState()
    setIsCovered(covers)

    return () => setIsCovered(false)
  }, [covers])
}
