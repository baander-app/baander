import { isIn, OPENS_OVER } from './key-owners'

export interface SearchKeyActions {
  /** Null where nothing can be searched, which leaves Ctrl+F to the browser. */
  onSearch: (() => void) | null
  /** Null while there are no finds. */
  onFindStep: ((step: 1 | -1) => void) | null
}

/** Takes the keys that search in a browser: Ctrl+F, F3 and Shift+F3, also while the focus is in a panel. */
export function takeSearchKey(event: KeyboardEvent, { onSearch, onFindStep }: SearchKeyActions): boolean {
  const { key, ctrlKey, metaKey, shiftKey, target } = event
  if (isIn(target, OPENS_OVER)) return false
  const isCommand = ctrlKey || metaKey
  if (isCommand && !shiftKey && key.toLowerCase() === 'f' && onSearch) onSearch()
  else if (!isCommand && key === 'F3' && onFindStep) onFindStep(shiftKey ? -1 : 1)
  else return false
  event.preventDefault()

  return true
}
