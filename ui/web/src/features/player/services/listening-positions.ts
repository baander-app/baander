/** A place in one of the files of a book or an episode. */
export interface ListeningPlace {
  file: string
  offsetMs: number
}

/** What the server keeps of a member's listening to one book or episode. */
export interface ListeningState {
  /** `timeMs` counts from the beginning of the item. Null opens the item at its beginning. */
  position: (ListeningPlace & { timeMs: number }) | null
  finishedAt: string | null
  /** Null while the member's default speed holds. */
  speed: number | null
  updatedAt: string | null
}

export interface ListeningReport extends ListeningPlace {
  observedAt: string
}

/** The member's positions and speeds, which the player reads and writes. */
export interface ListeningPositions {
  state(itemId: string): Promise<ListeningState>
  defaultSpeed(): Promise<number>
  /** The newest `observedAt` wins, so a report that arrives late or twice changes nothing. */
  report(itemId: string, report: ListeningReport): Promise<unknown>
  /** The address that takes a report as a `PUT`, for a page that goes away. */
  reportPath(itemId: string): string
  saveSpeed(itemId: string, speed: number): Promise<unknown>
}
