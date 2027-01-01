import { useEffect, useEffectEvent, type RefObject } from 'react'
import { isIn, isTaken, OPENS_OVER, TAKES_EVERY_KEY, TEXT_FIELD } from '@/features/reader/lib/key-owners'
import { takeSearchKey, type SearchKeyActions } from '@/features/reader/lib/search-keys'

interface BookKeyActions extends SearchKeyActions {
  /** The element whose engine takes the keys of the pages while it has the focus. */
  stage: RefObject<HTMLElement | null>
  /** Gives a key to the engine that somebody pressed outside of the pages. */
  onPagesKey: (key: string, isShifted: boolean) => void
  onEscape: () => void
  onFullScreen: () => void
  onBookmark: () => void
  onSwitchLists: () => void
  onGoBack: () => void
  /** One size larger or smaller, or with 0 the ordinary one. */
  onSize: (step: 1 | -1 | 0) => void
  /** Copies what is selected, if anything is. */
  onCopy: () => boolean
}

const PAGES_KEYS = /^(?:Arrow(?:Left|Right|Up|Down)|Page(?:Up|Down)|Home|End|Enter| )$/
const SIZES: Partial<Record<string, 1 | -1 | 0>> = { '+': 1, '=': 1, '-': -1, '0': 0 }

/**
 * The keys of the open book. It listens on the document while the event goes down, ahead of the global
 * shortcuts, which leave a prevented event alone. The engine takes the keys of the pages by itself while the
 * pages have the focus, and says of Escape by preventing it that the words needed it.
 */
export function useBookKeys({ stage, ...actions }: BookKeyActions): void {
  const onKeyDown = useEffectEvent((event: KeyboardEvent) => {
    const { key, target } = event
    if (event.defaultPrevented || event.altKey || takeSearchKey(event, actions)) return
    if (event.ctrlKey || event.metaKey) {
      const isCopy = key.toLowerCase() === 'c' && !event.shiftKey && !isIn(target, TAKES_EVERY_KEY)
      if (isCopy && actions.onCopy()) event.preventDefault()
      return
    }
    const isOnPages = target instanceof Node && stage.current?.contains(target) === true
    if (event.shiftKey && key !== '+') {
      if (isOnPages || !PAGES_KEYS.test(key) || isTaken(key, target)) return
      actions.onPagesKey(key, true)
      event.preventDefault()
      return
    }

    const everywhere = new Map([
      ['b', actions.onBookmark],
      ['o', actions.onSwitchLists],
      ['backspace', actions.onGoBack],
    ]).get(key.toLowerCase())
    if (everywhere) {
      if (isIn(target, TEXT_FIELD)) return
      // The global Backspace would leave the book, also from below a dialog.
      event.preventDefault()
      if (!event.repeat && !isIn(target, OPENS_OVER)) everywhere()
      return
    }

    if (isTaken(key, target)) return
    const size = SIZES[key]
    if (size !== undefined) actions.onSize(size)
    else if (key.toLowerCase() === 'f') { if (!event.repeat) actions.onFullScreen() }
    else if (PAGES_KEYS.test(key) && !isOnPages) actions.onPagesKey(key, false)
    else if (key === 'Escape' && !isOnPages) actions.onEscape()
    else return
    event.preventDefault()
  })
  /** What the engine has left alone. */
  const onLeftAlone = useEffectEvent((event: KeyboardEvent) => {
    if (event.key !== 'Escape' || event.defaultPrevented) return
    event.preventDefault()
    actions.onEscape()
  })

  useEffect(() => {
    const listener = (event: KeyboardEvent) => onKeyDown(event)
    document.addEventListener('keydown', listener, { capture: true })

    return () => document.removeEventListener('keydown', listener, { capture: true })
  }, [])
  useEffect(() => {
    const pages = stage.current
    const listener = (event: KeyboardEvent) => onLeftAlone(event)
    pages?.addEventListener('keydown', listener)

    return () => pages?.removeEventListener('keydown', listener)
  }, [stage])
}
