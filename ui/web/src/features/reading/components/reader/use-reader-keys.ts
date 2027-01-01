import { useEffect, useEffectEvent } from 'react'
import { isIn, isTaken, OPENS_OVER, TAKES_EVERY_KEY, TEXT_FIELD } from '@/features/reader/lib/key-owners'
import { takeSearchKey, type SearchKeyActions } from '@/features/reader/lib/search-keys'
import { pressKey, READER_KEYS, type ReaderChange, type ReaderKey } from './reader-state'

interface ReaderKeyActions extends SearchKeyActions {
  change: (change: ReaderChange) => void
  onFullScreen: () => void
  onEscape: () => void
  onBookmark: () => void
  onSwitchLists: () => void
  onGoBack: () => void
  /** Takes a key for the text that is read in the place of the pages, or says that it is none of its. */
  onText: (key: string) => boolean
  /** Takes a key for the words of the pages, or says that it is none of theirs. */
  onWords: (key: string, isShifted: boolean) => boolean
  /** Copies what is selected, if anything is. */
  onCopy: () => boolean
}

function isReaderKey(key: string): key is ReaderKey {
  return (READER_KEYS as readonly string[]).includes(key)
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
    if (event.defaultPrevented || event.altKey || takeSearchKey(event, actions)) return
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
    if (actions.onText(key) || actions.onWords(key, false)) return event.preventDefault()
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
