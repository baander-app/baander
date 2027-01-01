import { useCallback, useEffect, useState } from 'react'

/**
 * Lets the reader cover the application, in full screen where the browser has it. Safari on a phone
 * offers full screen to films alone; there the reader still gets the whole window.
 */
export function useFullWindow() {
  const [full, setFull] = useState(false)
  const hasFullScreen = typeof document.documentElement.requestFullscreen === 'function'

  const setFullWindow = useCallback((wanted: boolean) => {
    setFull(wanted)
    if (wanted && hasFullScreen) document.documentElement.requestFullscreen().catch(() => undefined)
  }, [hasFullScreen])

  useEffect(() => {
    if (!full) return
    const onChange = () => { if (!document.fullscreenElement) setFull(false) }
    document.addEventListener('fullscreenchange', onChange)

    return () => {
      document.removeEventListener('fullscreenchange', onChange)
      if (document.fullscreenElement) document.exitFullscreen().catch(() => undefined)
    }
  }, [full])

  return { full, hasFullScreen, setFullWindow }
}
