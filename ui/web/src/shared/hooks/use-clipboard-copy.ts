import { useCallback, useState } from 'react'
import { createLogger } from '@/shared/lib/logger'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'

export type ClipboardCopyState = 'idle' | 'copied' | 'failed'

const logger = createLogger('clipboard')

/**
 * Copies text to the clipboard and reports whether the last copy succeeded. A browser without the
 * Clipboard API, or one that refuses the write, reports `failed`. An outcome that settles after the
 * signed-in account changed is dropped, so a copy never reports into another account's view.
 */
export function useClipboardCopy(): { state: ClipboardCopyState; copy: (text: string) => Promise<void> } {
  const [state, setState] = useState<ClipboardCopyState>('idle')
  const copy = useCallback(async (text: string) => {
    const owner = captureOwnership()
    try {
      if (!navigator.clipboard) throw new Error('The clipboard is unavailable')
      await navigator.clipboard.writeText(text)
      if (isCurrentOwnership(owner)) setState('copied')
    } catch (failure: unknown) {
      logger.warn('Could not copy to the clipboard:', failure)
      if (isCurrentOwnership(owner)) setState('failed')
    }
  }, [])
  return { state, copy }
}
