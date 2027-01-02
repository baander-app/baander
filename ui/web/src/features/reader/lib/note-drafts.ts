import { createContext } from 'react'

/**
 * The words of notes that were typed and not saved, by what they belong to. They live as long as the reader or the
 * list that is open. Null where nothing keeps them.
 */
export const NoteDrafts = createContext<Map<string, string> | null>(null)
