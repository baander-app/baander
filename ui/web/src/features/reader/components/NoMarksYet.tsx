import { PageMessage } from '@/shared/components/page-layout'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { WordsByPointer } from '../lib/no-marks-yet'

/** Stands in the place of a list of bookmarks that is empty. */
export function NoMarksYet({ words }: { words: string | WordsByPointer }) {
  const byFinger = useMediaQuery('(pointer: coarse)')
  const shown = typeof words === 'string' ? words : words[byFinger ? 'finger' : 'mouse']

  return <PageMessage role="status">{shown}</PageMessage>
}
