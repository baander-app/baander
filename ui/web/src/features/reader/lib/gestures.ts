/** What is open, which decides what two taps and two fingers do. */
export type Read = 'magazine' | 'comic' | 'book'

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

const TWO_FINGERS = 'Two fingers apart or together'

/** What a finger does on the pages, the most frequent first. */
export const GESTURES: Record<Read, readonly Gesture[]> = {
  magazine: [
    ...TURN,
    { hand: 'Double tap on a column', effect: 'Fit it to the window, and go back' },
    { hand: TWO_FINGERS, effect: 'Make the page larger or smaller' },
    SELECT,
  ],
  comic: [
    ...TURN,
    { hand: 'Double tap', effect: 'Make the page larger, and go back' },
    { hand: TWO_FINGERS, effect: 'Make the page larger or smaller' },
  ],
  book: [
    ...TURN,
    { hand: 'Tap on a picture or a table', effect: 'Make it larger, and go back' },
    SELECT,
  ],
}
