import { useEffect, useCallback } from 'react'
import { MEDIA_SHORTCUTS } from '@/shared/lib/shortcut-definitions'
import { useMediaMode } from './use-media-mode'
import { useOfferedMediaTypes } from './use-offered-media-types'

function isInputFocused(): boolean {
  const el = document.activeElement
  if (!el) return false
  const tag = el.tagName.toLowerCase()
  if (tag === 'input' || tag === 'textarea' || tag === 'select') return true
  if ((el as HTMLElement).isContentEditable) return true
  return false
}

export function useMediaShortcuts() {
  const { switchMedia } = useMediaMode()
  const offered = useOfferedMediaTypes()

  const handleKeyDown = useCallback(
    (e: KeyboardEvent) => {
      if (isInputFocused()) return

      const isMeta = e.metaKey || e.ctrlKey
      if (!isMeta) return

      // Cmd+1 through Cmd+7 for media type switching
      const shortcut = MEDIA_SHORTCUTS.find(({ num }) => e.key === String(num))
      if (!shortcut || !offered.includes(shortcut.type)) return
      e.preventDefault()
      switchMedia(shortcut.type)
    },
    [switchMedia, offered],
  )

  useEffect(() => {
    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [handleKeyDown])
}
