import { useEffect, useEffectEvent } from 'react'
import { pressKey, READER_KEYS, type ReaderChange, type ReaderKey } from './reader-state'

interface ReaderKeyActions {
  change: (change: ReaderChange) => void
  onFullScreen: () => void
  onEscape: () => void
}

/** The sidebar and the context panel are asides; Escape closes them, not the issue. */
const TAKES_EVERY_KEY = 'aside, input, textarea, select, [contenteditable="true"], [role="dialog"], [role="alertdialog"], [role="menu"]'
const TAKES_ARROWS = '[role="slider"], [role="tab"], [role="radio"], [role="combobox"], [role="listbox"], [role="option"]'

function isReaderKey(key: string): key is ReaderKey {
  return (READER_KEYS as readonly string[]).includes(key)
}

/** Whether the focused control needs the key itself. */
function isTaken(key: string, target: EventTarget | null): boolean {
  if (!(target instanceof Element)) return false
  if (target.closest(TAKES_EVERY_KEY)) return true
  if (key === ' ') return target.closest('button, a[href], summary, [role="switch"], [role="checkbox"]') !== null

  return /^(?:Arrow|Page|Home|End)/.test(key) && target.closest(TAKES_ARROWS) !== null
}

/**
 * The keys of the open reader. It listens on the document, since a press on the player bar takes the
 * focus out of the reader, and while the event goes down, ahead of the global shortcuts, which leave a
 * prevented event alone. Keys with a modifier stay theirs.
 */
export function useReaderKeys({ change, onFullScreen, onEscape }: ReaderKeyActions): void {
  const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
    const { key } = event
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) return
    // Shift belongs to other shortcuts, except where a layout needs it to type a plus.
    if ((event.shiftKey && key !== '+') || isTaken(key, event.target)) return

    if (isReaderKey(key)) change(pressKey(key))
    else if (key.toLowerCase() === 'f') { if (!event.repeat) onFullScreen() }
    else if (key === 'Escape') onEscape()
    else return
    event.preventDefault()
  })

  useEffect(() => {
    const listener = (event: KeyboardEvent) => onKeyDown(event)
    document.addEventListener('keydown', listener, { capture: true })

    return () => document.removeEventListener('keydown', listener, { capture: true })
  }, [])
}
