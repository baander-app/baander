import { useState, type FocusEvent, type KeyboardEvent } from 'react'

const READS = /^(?:Arrow(?:Left|Right|Up|Down)|Page(?:Up|Down)|Home|End| )$/

/**
 * Tells in `data-by-tab` that the focus came to an element by the Tab key, until somebody reads there. `:focus-visible`
 * would hold as well when the application gives the focus to the pages as they open.
 */
export function useFocusByTab() {
  const [byTab, setByTab] = useState(false)

  return {
    'data-by-tab': byTab || undefined,
    onKeyDown: ({ key }: KeyboardEvent) => { if (READS.test(key)) setByTab(false) },
    onKeyUp: ({ key, target, currentTarget }: KeyboardEvent) => {
      if (key === 'Tab' && target === currentTarget) setByTab(true)
    },
    onBlur: ({ target, currentTarget }: FocusEvent) => { if (target === currentTarget) setByTab(false) },
    onPointerDown: () => setByTab(false),
  }
}
