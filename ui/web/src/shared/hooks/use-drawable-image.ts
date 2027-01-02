import { useState } from 'react'

/** What arrives under the address of a picture can be none. The browser would show a sign of its own for it. */
export function useDrawableImage(src: string | null): { src: string | null; onError: () => void } {
  const [broken, setBroken] = useState<string | null>(null)

  return { src: src === broken ? null : src, onError: () => setBroken(src) }
}
