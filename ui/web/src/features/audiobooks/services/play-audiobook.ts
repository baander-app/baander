import { playSpokenItem } from '@/features/player/services/spoken-controls'

interface PlayOptions {
  /** Where to begin, in milliseconds of the whole book, as the server gives the chapters. */
  fromMs?: number
}

/** Plays a book from a place in it, or from where the member stopped. */
export function playAudiobook(bookId: string, { fromMs }: PlayOptions = {}): Promise<void> {
  return playSpokenItem(bookId, fromMs === undefined ? undefined : fromMs / 1000)
}
