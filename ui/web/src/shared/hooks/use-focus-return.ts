import { useRef } from 'react'

interface AutoFocusHandlers {
  onOpenAutoFocus?: (event: Event) => void
  onCloseAutoFocus?: (event: Event) => void
}

/**
 * Radix gives the focus of a closed dialog to the trigger inside of its root, and drops it where a dialog has none,
 * such as one that a key opened. These handlers give it back to what had it. A handler of the dialog that prevents
 * the event comes first.
 */
export function useFocusReturn({ onOpenAutoFocus, onCloseAutoFocus }: AutoFocusHandlers): Required<AutoFocusHandlers> {
  const opener = useRef<Element | null>(null)

  return {
    onOpenAutoFocus: event => {
      opener.current = document.activeElement
      onOpenAutoFocus?.(event)
    },
    onCloseAutoFocus: event => {
      onCloseAutoFocus?.(event)
      const target = opener.current
      if (event.defaultPrevented || !(target instanceof HTMLElement) || target === document.body || !target.isConnected) return
      event.preventDefault()
      target.focus({ preventScroll: true })
    },
  }
}
