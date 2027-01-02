import { useRef } from 'react'
import type { BookEventOf } from '../../../../../../book-view/src/index.ts'

/**
 * What to do about pictures that do not come. The pages themselves say so in their place, with Retry. The address of the
 * files may have run out while the computer slept, so it is asked for again first, and the pictures after that.
 *
 * @param askForFiles asks for the address again
 * @param retry loads the pictures again that have failed
 * @param speak says something once, for a screen reader
 */
export function useMissingPictures(askForFiles: () => Promise<unknown>, retry: () => void, speak: (text: string) => void) {
  const hasAsked = useRef(false)
  const said = useRef('')
  const say = (text: string) => {
    if (said.current === text) return
    said.current = text
    speak(text)
  }

  return ({ loading, failed }: BookEventOf<'pictures'>) => {
    const reason = failed === 1 ? 'The picture could not be loaded.' : `${failed} pictures could not be loaded.`
    if (loading === 0 && failed === 0) {
      hasAsked.current = false
      said.current = ''
    } else if (failed === 0) {
      say('Loading the picture…')
    } else if (hasAsked.current) {
      say(reason)
    } else {
      hasAsked.current = true
      askForFiles().then(retry).catch(() => say(reason))
    }
  }
}
