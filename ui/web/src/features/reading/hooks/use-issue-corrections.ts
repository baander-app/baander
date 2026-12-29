import { useRef, useState, type RefObject } from 'react'
import type { OpenCorrection } from '../lib/issue-corrections'

/** The open correction of an administrator. `fallback` takes the focus when the opening control is gone. */
export function useIssueCorrections(fallback: RefObject<HTMLElement | null>) {
  const [open, setOpen] = useState<OpenCorrection | null>(null)
  const opener = useRef<HTMLElement | null>(null)

  return {
    open,
    start: (correction: OpenCorrection, control: HTMLElement | null) => {
      opener.current = control
      setOpen(correction)
    },
    close: () => setOpen(null),
    restoreFocus: () => {
      const target = opener.current?.isConnected ? opener.current : fallback.current
      target?.focus()
    },
  }
}
