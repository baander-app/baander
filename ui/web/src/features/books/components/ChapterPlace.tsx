import { PlaceBehindName } from '@/features/reader/components/MarkRow'
import { ContentText } from '@/shared/typography'
import type { NamedPlace } from '../lib/book-marks'
import { percent } from '../lib/book-state'

/** A place by its chapter and the share of the book before it. A long title is cut with its comma, and the share stays. */
export function ChapterPlace({ at: { chapter, progress }, language }: { at: NamedPlace; language: string | null }) {
  if (chapter === null) return <PlaceBehindName name={percent(progress)} />

  return (
    <PlaceBehindName name={<><ContentText text={chapter} language={language} textRole="caption" />,</>}>
      {`\u00a0${percent(progress)}`}
    </PlaceBehindName>
  )
}
