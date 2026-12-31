import { useLibraries } from '@/features/library/hooks/use-libraries'

/** What the member has to read. Until the libraries are known, or without any, it is issues alone. */
export function useReadingKinds(): { issues: boolean; books: boolean } {
  const { data: libraries = [] } = useLibraries()
  const has = (type: 'publication' | 'book') => libraries.some(library => library.type === type)
  const books = has('book')

  return { issues: !books || has('publication'), books }
}
