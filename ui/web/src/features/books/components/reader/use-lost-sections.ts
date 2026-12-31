import { useRef, useState } from 'react'
import type { BookEventOf } from '../../../../../../book-view/src/index.ts'

/**
 * What to do about a section that does not come. The address of the files may have run out while the computer
 * slept, so it is asked for again first, and only a section that fails then too is left to the member.
 *
 * @param askForFiles asks for the address again
 * @param retry loads the sections again that have failed
 */
export function useLostSections(askForFiles: () => Promise<unknown>, retry: () => void) {
  const [lost, setLost] = useState<number | null>(null)
  const askedAgain = useRef(new Set<number>())

  return {
    isLost: lost !== null,
    /** Other pages are in sight. */
    forget: () => setLost(null),
    hear: ({ section, state }: BookEventOf<'section'>) => {
      if (state === 'shown') askedAgain.current.delete(section)
      if (state !== 'failed') {
        setLost(current => current === section ? null : current)
      } else if (askedAgain.current.has(section)) {
        setLost(section)
      } else {
        askedAgain.current.add(section)
        askForFiles().then(retry).catch(() => setLost(section))
      }
    },
    tryAgain: () => {
      askedAgain.current.clear()
      setLost(null)
      retry()
    },
  }
}
