import { useState } from 'react'
import { MarkList } from '@/features/reader/components/MarkList'
import { PlaceName } from '@/features/reader/components/place-entry'
import { marksAsText } from '@/features/reader/lib/marks-as-text'
import type { IssueDetail, PageMark } from '../../api/types'
import type { PageMarks } from '../../hooks/use-page-marks'
import { issueFullName } from '../../lib/issue-label'
import { isHighlight, markLabel, markName, NO_BOOKMARKS_YET, NO_PAGES_BOOKMARKED_YET, saysNothing } from '../../lib/page-marks'
import type { SmallPictures } from '../../services/small-pictures'
import { useSmallPicture, useSmallPictures } from '../../services/use-page-pictures'
import { pageAspect, type PageSizes } from './page-spreads'
import { SmallPage } from './SmallPage'

/** In px. */
const PICTURE_WIDTH = 32

interface PictureOfMarkProps {
  pictures: SmallPictures
  page: number
  pageSizes: PageSizes
}

function PictureOfMark({ pictures, page, pageSizes }: PictureOfMarkProps) {
  const size = { width: PICTURE_WIDTH, height: PICTURE_WIDTH / pageAspect(pageSizes, page) }

  return <SmallPage src={useSmallPicture(pictures, page)} size={size} />
}

interface IssueMarkListProps {
  issue: IssueDetail
  marks: PageMarks
  /** The pages that the reader shows. */
  shown: readonly number[]
  onChoose: (mark: PageMark, byPointer: boolean) => void
  onWriteNote: (mark: PageMark) => void
  onLoseFocus: () => void
}

/** The member's bookmarks and highlights in an issue. A bookmark without a note shows its page. */
export function IssueMarkList({ issue, marks, shown, ...actions }: IssueMarkListProps) {
  const { publicId, kind, pageSizes } = issue
  const [drawn, setDrawn] = useState<readonly string[]>([])
  const pictured = marks.marks.filter(mark => saysNothing(mark) && drawn.includes(mark.publicId))
  const pictures = useSmallPictures(publicId, pictured.map(({ page }) => page))

  return (
    <MarkList
      {...marks}
      {...actions}
      emptyText={kind === 'comic' ? NO_PAGES_BOOKMARKED_YET : NO_BOOKMARKS_YET}
      asText={() => marksAsText(issueFullName(issue), marks.marks.map(mark => ({ ...mark, place: `Page ${mark.page}` })))}
      namesOf={mark => ({
        place: <PlaceName>Page {mark.page}</PlaceName>,
        name: markName(mark),
        label: isHighlight(mark) ? markLabel(mark) : undefined,
        picture: saysNothing(mark) && <PictureOfMark pictures={pictures} page={mark.page} pageSizes={pageSizes} />,
      })}
      isShown={({ page }) => shown.includes(page)}
      onDraw={setDrawn}
    />
  )
}
