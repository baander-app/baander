import { useItemPlayAction, type PlayAction } from '@/features/spoken-audio/hooks/use-played-item'
import type { Audiobook } from '../api/types'
import { playAudiobook } from '../services/play-audiobook'

/** What the play button of a book does. */
export function usePlayAction(book: Pick<Audiobook, 'publicId' | 'listening'>): PlayAction {
  return useItemPlayAction(book, () => playAudiobook(book.publicId))
}
