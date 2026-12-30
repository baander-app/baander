import { useLocation } from 'react-router-dom'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'

/** The global shortcuts, which the reader goes ahead of. */
export function KeyboardShortcuts() {
  useKeyboardShortcuts()

  return null
}

export function Address() {
  const { pathname, search } = useLocation()

  return (
    <>
      <output aria-label="Path">{pathname}</output>
      <output aria-label="Address">{search}</output>
    </>
  )
}
