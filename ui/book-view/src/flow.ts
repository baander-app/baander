import type { Book } from './book.ts'
import type { Box, BookSection, Look, Place, PlaceCause, ShownPage } from './messages.ts'
import type { Size } from './geometry.ts'
import type { Sheet } from './sheet.ts'

/** Where to go in a section. */
export type Goal =
  | { readonly section: number; readonly character: number }
  | { readonly section: number; readonly element: string }
  /** To its last page. */
  | { readonly section: number; readonly end: true }

/** A way to a place, with what brought it about. */
export interface Errand {
  readonly goal: Goal
  readonly by: PlaceCause
}

/** What is in sight. */
export interface Sight {
  readonly start: Place
  readonly end: Place
  readonly pages: readonly ShownPage[]
}

/** What the pages and the scrolling text need from the engine around them. */
export interface FlowHost {
  readonly stage: HTMLElement
  readonly size: Size
  /** An app can open a book before its view has a size. The way to the place waits for that, as for the section. */
  readonly hasRoom: boolean
  readonly book: Book
  readonly look: Look
  /** Turns without a movement. */
  readonly isStill: boolean
  /** The sheet of a section, which begins to load when it is new. */
  sheet(section: BookSection): Sheet
  /** The sheet of a section, if it has one already. */
  opened(section: number): Sheet | null
  /** Lets go of the sheets of all other sections. */
  keep(sections: ReadonlySet<number>): void
  /** The sheet has a new layout, on which the marks are drawn anew. */
  onLaid(sheet: Sheet): void
  onSight(by: PlaceCause): void
  onEdge(side: 'start' | 'end'): void
  onState(sheet: Sheet): void
}

/** The two ways through a book: page by page, or as one long page. */
export interface Flow {
  /** The sheets in sight, in reading order. */
  readonly sheets: readonly Sheet[]
  readonly sight: Sight | null
  /** The character that stays in sight when the layout changes, however often it does. */
  readonly anchor: Place | null
  /** Where the way leads that waits for its section. */
  readonly pending: Errand | null
  go(goal: Goal, by: PlaceCause): void
  turn(step: 1 | -1): void
  /** Moves by a key that does not turn whole pages, or says that it has no such movement. */
  nudge(step: 1 | -1): boolean
  /** Lays everything out for another look or size and keeps the words in sight. */
  relay(): void
  /** A section has come, has changed, or has failed. */
  onSheet(sheet: Sheet): void
  /** Lets a sheet load that is not in sight. */
  load(sheet: Sheet): void
  /** The parts of a sheet that hold the text in sight, in the pixels of the sheet. */
  areasOf(sheet: Sheet): readonly Box[]
  /** Brings a character into sight that the keys lead to, also in a section beside those in sight. */
  show(sheet: Sheet, character: number): void
  /** The pages follow a finger sideways. */
  drag(by: number): void
  /** The finger lets go. The pages turn to the side that it moved from, or go back. */
  release(turns: boolean): void
  /** Mends what a screen reader has scrolled. */
  mend(): void
  dispose(): void
}

export function goalOf(goal: Goal, sheet: Sheet): number {
  const { content } = sheet
  if (!content || 'end' in goal) return Math.max(0, (content?.text.length ?? 1) - 1)
  if ('character' in goal) return Math.max(0, Math.min(goal.character || 0, content.text.length - 1))
  const element = content.elementNamed(goal.element)

  return element ? content.text.placeOf(element) : 0
}

/** Runs a movement of `ms` and answers how to end it at once. */
export function animate(ms: number, paint: (share: number) => void, onEnd: () => void): () => void {
  const begun = performance.now()
  let frame = 0
  const step = (now: number) => {
    const share = Math.max(0, Math.min((now - begun) / ms, 1))
    paint(1 - (1 - share) ** 3)
    if (share < 1) frame = requestAnimationFrame(step)
    else onEnd()
  }
  frame = requestAnimationFrame(step)

  return () => {
    cancelAnimationFrame(frame)
    paint(1)
    onEnd()
  }
}

export const TURN_MS = 120
