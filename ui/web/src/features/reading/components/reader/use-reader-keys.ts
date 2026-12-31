import { useEffect, useEffectEvent } from 'react'
import { pressKey, READER_KEYS, type ReaderChange, type ReaderKey } from './reader-state'

interface ReaderKeyActions {
  change: (change: ReaderChange) => void
  onFullScreen: () => void
  onEscape: () => void
  onBookmark: () => void
  onSwitchLists: () => void
  onGoBack: () => void
  /** Takes a key for the words of the pages, or says that it is none of theirs. */
  onWords: (key: string, isShifted: boolean) => boolean
  /** Copies what is selected, if anything is. */
  onCopy: () => boolean
}

const TEXT_FIELD = 'input, textarea, select, [contenteditable="true"]'
/** What fades out after it closed keeps the focus for a moment, but takes no key any more. */
const OPENS_OVER = ['dialog', 'alertdialog', 'menu']
  .map(role => `[role="${role}"]:not([data-state="closed"])`)
  .join(', ')
/** The sidebar and the context panel are asides; Escape closes them, not the issue. */
const TAKES_EVERY_KEY = `aside, ${TEXT_FIELD}, ${OPENS_OVER}`
const TAKES_ARROWS = '[role="toolbar"], [role="slider"], [role="tab"], [role="radio"], [role="combobox"], [role="listbox"], [role="option"]'

function isReaderKey(key: string): key is ReaderKey {
  return (READER_KEYS as readonly string[]).includes(key)
}

function isIn(target: EventTarget | null, places: string): boolean {
  return target instanceof Element && target.closest(places) !== null
}

/** Whether the focused control needs the key itself. */
function isTaken(key: string, target: EventTarget | null): boolean {
  if (isIn(target, TAKES_EVERY_KEY)) return true
  if (key === ' ' || key === 'Enter') return isIn(target, 'button, a[href], summary, [role="switch"], [role="checkbox"]')

  return /^(?:Arrow|Page|Home|End)/.test(key) && isIn(target, TAKES_ARROWS)
}

/**
 * The keys of the open reader. It listens on the document, since a press on the sidebar takes the
 * focus out of the reader, and while the event goes down, ahead of the global shortcuts, which leave a
 * prevented event alone. Keys with a modifier stay theirs. The keys of the bookmark, the lists and the
 * way back work wherever no text is typed, also in a panel.
 */
export function useReaderKeys({ change, ...actions }: ReaderKeyActions): void {
  const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
    const { key, target } = event
    if (event.defaultPrevented || event.altKey) return
    if (event.ctrlKey || event.metaKey) {
      const isCopy = key.toLowerCase() === 'c' && !event.shiftKey && !isIn(target, TAKES_EVERY_KEY)
      if (isCopy && actions.onCopy()) event.preventDefault()
      return
    }
    // Shift belongs to other shortcuts, except where it selects words or where a layout needs it to type a plus.
    if (event.shiftKey && key !== '+') {
      if (/^(?:Arrow|Home|End)/.test(key) && !isTaken(key, target) && actions.onWords(key, true)) event.preventDefault()
      return
    }

    const everywhere = new Map([
      ['b', actions.onBookmark],
      ['o', actions.onSwitchLists],
      ['backspace', actions.onGoBack],
    ]).get(key.toLowerCase())
    if (everywhere) {
      if (isIn(target, TEXT_FIELD)) return
      // The global Backspace would leave the issue, also from below a dialog.
      event.preventDefault()
      if (!event.repeat && !isIn(target, OPENS_OVER)) everywhere()
      return
    }

    if (isTaken(key, target)) return
    if (actions.onWords(key, false)) return event.preventDefault()
    if (isReaderKey(key)) change(pressKey(key))
    else if (key.toLowerCase() === 'f') { if (!event.repeat) actions.onFullScreen() }
    else if (key === 'Escape') actions.onEscape()
    else return
    event.preventDefault()
  })

  useEffect(() => {
    const listener = (event: KeyboardEvent) => onKeyDown(event)
    document.addEventListener('keydown', listener, { capture: true })

    return () => document.removeEventListener('keydown', listener, { capture: true })
  }, [])
}
