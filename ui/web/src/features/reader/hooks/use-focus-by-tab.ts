import { useEffect, useRef, useState, type FocusEvent, type KeyboardEvent } from 'react'

const READS = /^(?:Arrow(?:Left|Right|Up|Down)|Page(?:Up|Down)|Home|End| )$/
const MODIFIER = /^(?:Alt|AltGraph|Control|Meta|Shift)$/

/**
 * Tells in `data-by-tab` that a key brought the focus to an element, such as Tab, or Escape in a panel, until somebody
 * reads there. `:focus-visible` would hold as well when the application gives the focus to the pages as they open.
 */
export function useFocusByTab() {
  const [byTab, setByTab] = useState(false)
  /** The last key since this element is there, and null after a pointer or another window. */
  const lastKey = useRef<string | null>(null)

  useEffect(() => {
    const onKey = ({ key }: globalThis.KeyboardEvent) => { if (!MODIFIER.test(key)) lastKey.current = key }
    const forget = () => { lastKey.current = null }
    document.addEventListener('keydown', onKey, { capture: true })
    document.addEventListener('pointerdown', forget, { capture: true })
    window.addEventListener('blur', forget)

    return () => {
      document.removeEventListener('keydown', onKey, { capture: true })
      document.removeEventListener('pointerdown', forget, { capture: true })
      window.removeEventListener('blur', forget)
    }
  }, [])

  return {
    'data-by-tab': byTab || undefined,
    onKeyDown: ({ key }: KeyboardEvent) => { if (READS.test(key)) setByTab(false) },
    onFocus: ({ target, currentTarget }: FocusEvent) => {
      if (target === currentTarget && lastKey.current !== null && !READS.test(lastKey.current)) setByTab(true)
    },
    onBlur: ({ target, currentTarget }: FocusEvent) => { if (target === currentTarget) setByTab(false) },
    onPointerDown: () => setByTab(false),
  }
}
