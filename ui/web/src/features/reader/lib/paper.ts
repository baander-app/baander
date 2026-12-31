export type PagePaper = 'printed' | 'warm' | 'dimmed' | 'inverted'

export const PAPERS: readonly { value: PagePaper; name: string }[] = [
  { value: 'printed', name: 'As printed' },
  { value: 'warm', name: 'Warm' },
  { value: 'dimmed', name: 'Dimmed' },
  { value: 'inverted', name: 'Inverted' },
]
