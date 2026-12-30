import { toast } from 'sonner'

/** Plays a book from `time`, in seconds of the whole book, or from where the member stopped. */
export type AudiobookPlayer = (bookId: string, time?: number) => Promise<void>

const noPlayer: AudiobookPlayer = () => Promise.reject(new Error('This page has no player for audiobooks.'))

let player = noPlayer

/** Gives the pages the player that they start books in, until the returned function takes it away. */
export function provideAudiobookPlayer(next: AudiobookPlayer): () => void {
  player = next
  return () => {
    if (player === next) player = noPlayer
  }
}

interface PlayOptions {
  /** Where to begin, in milliseconds of the whole book, as the server gives the chapters. */
  fromMs?: number
}

export async function playAudiobook(bookId: string, { fromMs }: PlayOptions = {}): Promise<void> {
  try {
    await player(bookId, fromMs === undefined ? undefined : fromMs / 1000)
  } catch (error) {
    toast.error('The audiobook could not be played.', {
      description: error instanceof Error ? error.message : undefined,
    })
  }
}
