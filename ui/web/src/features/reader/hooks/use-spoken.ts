import { useState } from 'react'
import type { Spoken } from '../components/Announcement'

/** What the reader says once, such as the word that the keys lead to. */
export function useSpoken() {
  const [spoken, setSpoken] = useState<Spoken>({ count: 0, text: '' })

  return { spoken, speak: (text: string) => setSpoken(({ count }) => ({ count: count + 1, text })) }
}
