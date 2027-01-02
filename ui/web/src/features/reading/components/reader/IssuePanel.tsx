import type { Ref } from 'react'
import { MarkList } from '@/features/reader/components/MarkList'
import { PanelFrame } from '@/features/reader/components/PanelFrame'
import { PlaceName } from '@/features/reader/components/place-entry'
import { marksAsText } from '@/features/reader/lib/marks-as-text'
import type { IssueDetail, PageMark } from '../../api/types'
import type { PageMarks } from '../../hooks/use-page-marks'
import { issueFullName } from '../../lib/issue-label'
import { isHighlight, markLabel, markName, NO_BOOKMARKS_YET, NO_PAGES_BOOKMARKED_YET } from '../../lib/page-marks'
import { IssueSearch } from './IssueSearch'
import { PageOverview } from './PageOverview'

export type PanelTab = 'pages' | 'bookmarks' | 'search'

interface IssuePanelProps {
  ref: Ref<HTMLElement>
  tab: PanelTab
  issue: IssueDetail
  pageCount: number
  rightToLeft: boolean
  /** The pages that stand side by side in the reader, or null where each stands alone. */
  spreads: readonly (readonly number[])[] | null
  hasText: boolean
  marks: PageMarks
  query: string
  /** The pages that the reader shows. */
  shown: readonly number[]
  onSwitchTab: (tab: PanelTab) => void
  onSearch: (query: string) => void
  /** @param byPointer whether a pointer chose the page, which leaves the focus to the pages */
  onChoose: (page: number, byPointer: boolean) => void
  onChooseMark: (mark: PageMark, byPointer: boolean) => void
  onChooseFind: (page: number, byPointer: boolean) => void
  /** Leads to the next page with a find, or null while there is none. */
  onNextFind: (() => void) | null
  onWriteNote: (mark: PageMark) => void
  onLoseFocus: () => void
  onClose: () => void
}

/** The lists that lead to a page. */
export function IssuePanel({
  ref,
  tab,
  issue,
  pageCount,
  rightToLeft,
  spreads,
  hasText,
  marks,
  query,
  shown,
  onSwitchTab,
  onSearch,
  onChoose,
  onChooseMark,
  onChooseFind,
  onNextFind,
  onWriteNote,
  onLoseFocus,
  onClose,
}: IssuePanelProps) {
  const { publicId: issueId, kind, pageSizes } = issue
  const title = issueFullName(issue)
  const isComic = kind === 'comic'
  const pages = (
    <PageOverview
      issueId={issueId}
      pageCount={pageCount}
      pageSizes={pageSizes}
      rightToLeft={rightToLeft}
      spreads={spreads}
      shown={shown}
      isBookmarked={marks.isBookmarked}
      hasNote={marks.hasNote}
      onChoose={onChoose}
    />
  )
  const bookmarks = (
    <MarkList
      {...marks}
      emptyText={isComic ? NO_PAGES_BOOKMARKED_YET : NO_BOOKMARKS_YET}
      asText={() => marksAsText(title, marks.marks.map(mark => ({ ...mark, place: `Page ${mark.page}` })))}
      namesOf={mark => ({
        place: <PlaceName>Page {mark.page}</PlaceName>,
        name: markName(mark),
        label: isHighlight(mark) ? markLabel(mark) : undefined,
      })}
      isShown={({ page }) => shown.includes(page)}
      onChoose={onChooseMark}
      onWriteNote={onWriteNote}
      onLoseFocus={onLoseFocus}
    />
  )
  const search = (
    <IssueSearch
      issueId={issueId}
      hasText={hasText}
      query={query}
      shown={shown}
      onSearch={onSearch}
      onChoose={onChooseFind}
      onNext={onNextFind}
    />
  )

  return (
    <PanelFrame<PanelTab>
      ref={ref}
      label={isComic ? 'Pages and bookmarks' : 'Pages, bookmarks and search'}
      tabsLabel="Find a page"
      tab={tab}
      lists={[
        { tab: 'pages', name: 'Pages', content: pages },
        { tab: 'bookmarks', name: 'Bookmarks', content: bookmarks },
        ...(isComic ? [] : [{ tab: 'search' as const, name: 'Search', content: search }]),
      ]}
      onSwitchTab={onSwitchTab}
      onClose={onClose}
    />
  )
}
