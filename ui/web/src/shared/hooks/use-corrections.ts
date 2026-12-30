import { useCallback, useRef, useState } from 'react'

/** What an administrator corrects now. `fallback` takes the focus when the opening control is gone. */
export function useCorrections<T>(fallback: () => HTMLElement | null) {
  const [open, setOpen] = useState<T | null>(null)
  const opener = useRef<HTMLElement | null>(null)
  const start = useCallback((correction: T, control: HTMLElement | null) => {
    opener.current = control
    setOpen(correction)
  }, [])

  return {
    open,
    start,
    close: () => setOpen(null),
    restoreFocus: () => {
      const target = opener.current?.isConnected ? opener.current : fallback()
      target?.focus()
    },
  }
}
