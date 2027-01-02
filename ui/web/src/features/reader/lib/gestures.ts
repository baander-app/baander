import type { MouseHand, ReaderHands } from '@/shared/components/keyboard-shortcuts-help'

/** What is open, which decides what a hand can do. A picture book is a book that has no words to select or to find. */
export type Read = 'magazine' | 'comic' | 'book' | 'pictureBook'

export interface Gesture {
  hand: string
  effect: string
}

const TURN: Gesture[] = [
  { hand: 'Tap at the left or right edge', effect: 'Turn the page' },
  { hand: 'Swipe', effect: 'Turn the page' },
  { hand: 'Tap in the middle', effect: 'Show or hide the bars' },
]

const SELECT: Gesture = { hand: 'Hold a word', effect: 'Select it, and more as the finger moves on' }
const ZOOM: Gesture = { hand: 'Two fingers apart or together', effect: 'Make the page larger or smaller' }
const TAP_TWICE: Gesture = { hand: 'Double tap', effect: 'Make the page larger, and go back' }

/** What a finger does on the pages, the most frequent first. */
export const GESTURES: Record<Read, readonly Gesture[]> = {
  magazine: [
    ...TURN,
    { hand: 'Double tap on a column', effect: 'Fit it to the window, and go back' },
    ZOOM,
    SELECT,
  ],
  comic: [...TURN, TAP_TWICE, ZOOM],
  book: [
    ...TURN,
    { hand: 'Tap on a picture or a table', effect: 'Make it larger, and go back' },
    SELECT,
  ],
  pictureBook: [...TURN, TAP_TWICE, ZOOM],
}

const DRAG: MouseHand = { effect: 'Select words', hand: 'Drag over them' }
const WHEEL: MouseHand = { effect: 'Zoom in or out', key: 'Ctrl', hand: 'Wheel' }
const CLICK_TWICE: MouseHand = { effect: 'Make the page larger, and go back', hand: 'Double click' }

const MOUSE: Record<Read, readonly MouseHand[]> = {
  magazine: [{ effect: 'Make a column as wide as the window, and go back', hand: 'Double click' }, WHEEL, DRAG],
  comic: [CLICK_TWICE, WHEEL],
  book: [{ effect: 'Make a picture or a table larger, and go back', hand: 'Click' }, DRAG],
  pictureBook: [CLICK_TWICE, WHEEL],
}

export function handsOf(reads: Read): ReaderHands {
  return { hasWords: reads === 'magazine' || reads === 'book', mouse: MOUSE[reads] }
}
