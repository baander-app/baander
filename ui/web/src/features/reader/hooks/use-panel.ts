import { useRef, useState, type RefObject } from 'react'
import { flushSync } from 'react-dom'

/** The attribute of a button that opens the panel. */
export const OPENS_PANEL = { 'data-opens-panel': '' }

/** The button that a key has pressed. A pointer leaves the focus to the pages before its press counts. */
const pressedButton = () => document.activeElement?.closest<HTMLElement>('[data-opens-panel]') ?? null

interface PanelOptions<List extends string> {
  element: RefObject<HTMLElement | null>
  /** The tab that is open from the start. */
  opensAt?: List | 'search' | null
  /** The list that the panel showed last on this device. */
  lastList: List
  keepList: (list: List) => void
  /** Whether the panel covers the pages, so that it needs the focus. */
  coversPages: boolean
  focusPages: () => void
}

/** The panel beside the pages: which of its tabs is open, and where the focus goes. */
export function usePanel<List extends string>({
  element,
  opensAt = null,
  lastList,
  keepList,
  coversPages,
  focusPages,
}: PanelOptions<List>) {
  const [tab, setTab] = useState<List | 'search' | null>(opensAt)
  /** What gets the focus back from the panel, or null for the pages. */
  const opener = useRef<HTMLElement | null>(null)

  const focus = () => {
    const target = element.current?.querySelector<HTMLElement>('[data-opens-here]')
      ?? element.current?.querySelector<HTMLElement>('[role="tab"][data-state="active"]')
    target?.focus()
  }
  const show = (next: List | 'search') => {
    setTab(next)
    if (next !== 'search') keepList(next)
  }
  const open = (next: List | 'search', takesFocus: boolean) => {
    opener.current = pressedButton()
    flushSync(() => show(next))
    if (takesFocus || coversPages) focus()
  }
  const close = () => {
    const button = pressedButton() ?? opener.current
    opener.current = null
    // The pages and the bars take no focus while the panel covers them.
    flushSync(() => setTab(null))
    if (button?.isConnected) button.focus()
    else focusPages()
  }

  return {
    tab,
    show,
    focus,
    close,
    /** A choice in the panel leads to the pages, unless a key made it beside them. */
    leadToPages: (byPointer: boolean) => {
      opener.current = null
      if (coversPages) close()
      else if (byPointer) focusPages()
    },
    /**
     * Gives the focus back from the note of a mark.
     *
     * @param button what opened the note, or nothing when that was an entry of the list
     */
    focusBehindNote: (markId: string | undefined, button: HTMLElement | null | undefined) => {
      const opener = button ?? element.current?.querySelector<HTMLElement>(`[data-mark="${markId}"]`)
      if (opener) opener.focus()
      else if (tab) focus()
      else focusPages()
    },
    switchLists: (byKey: boolean) => {
      if (tab === null || tab === 'search') return open(lastList, byKey)
      if (!byKey) opener.current = null
      close()
    },
    /** Opens the search, or brings the focus to its field again. */
    openSearch: () => open('search', true),
    switchSearch: () => {
      if (tab !== 'search') return open('search', true)
      // A key that pressed the button has left the focus on it.
      opener.current = null
      close()
    },
  }
}
