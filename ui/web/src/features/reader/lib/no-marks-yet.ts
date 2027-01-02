/** A sentence that names a key only where there is a mouse, and so most likely a keyboard. */
export interface WordsByPointer {
  mouse: string
  finger: string
}

const sentence = (how: string, hasWords: boolean) => (
  `No bookmarks yet. While you read, press ${how}${hasWords ? ', or select words to highlight them' : ''}.`
)

/** What stands in the place of an empty list of bookmarks. */
export function noMarksYet(hasWords: boolean): WordsByPointer {
  return {
    mouse: sentence('the ribbon in the upper bar or the key B', hasWords),
    finger: sentence('the ribbon in the upper bar', hasWords),
  }
}
