import { useEffect, useCallback } from 'react'
import { MEDIA_TYPES } from '../stores/media-mode-store'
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
  const readingOffered = useOfferedMediaTypes().includes('ebooks')

  const handleKeyDown = useCallback(
    (e: KeyboardEvent) => {
      if (isInputFocused()) return

      const isMeta = e.metaKey || e.ctrlKey
      if (!isMeta) return

      // Cmd+1 through Cmd+6 for media type switching
      const num = parseInt(e.key, 10)
      if (num >= 1 && num <= MEDIA_TYPES.length) {
        const mediaType = MEDIA_TYPES[num - 1]
        if (mediaType === 'ebooks' && !readingOffered) return
        e.preventDefault()
        switchMedia(mediaType)
      }
    },
    [switchMedia, readingOffered],
  )

  useEffect(() => {
    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [handleKeyDown])
}
