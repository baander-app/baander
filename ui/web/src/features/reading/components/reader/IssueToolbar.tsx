import type { ReactNode } from 'react'
import { ReaderToolbar } from '@/features/reader/components/ReaderToolbar'
import { useDownloadIssue } from '../../api/hooks'
import type { IssueDetail } from '../../api/types'
import { issueLabel } from '../../lib/issue-label'
import { bookmarkLabel } from '../../lib/page-marks'
import type { ReaderView } from '../../stores/reader-view-store'
import { IssueName } from '../IssueName'
import type { PanelTab } from './IssuePanel'
import { IssueViewPanel } from './IssueViewPanel'

interface IssueToolbarProps {
  issue: IssueDetail
  /** The page that the bookmark concerns. */
  page: number
  bookmarked: boolean
  view: ReaderView
  /** How much larger than the chosen size the page is shown. */
  zoom: number
  rightToLeft: boolean
  twoPages: boolean
  shifted: boolean
  /** Whether the words are read in the place of the pages, or null for an issue that has none. */
  asText: boolean | null
  full: boolean
  panel: PanelTab | null
  /** Whether the download and full screen have to stand in the panel View. */
  short: boolean
  /** Whether there is room for words in the place of the icons. */
  hasWords: boolean
  noteOffer: ReactNode
  onBack: () => void
  onBookmark: () => void
  onSwitchSearch: () => void
  onSwitchLists: (byKey: boolean) => void
  onChooseView: (choice: Partial<ReaderView>) => void
  onChooseDirection: (rightToLeft: boolean) => void
  onShiftPairs: () => void
  onReadAsText: (asText: boolean) => void
  onSwitchFull: (() => void) | null
  onFocusPages: () => void
}

export function IssueToolbar({
  issue,
  page,
  bookmarked,
  view,
  zoom,
  rightToLeft,
  twoPages,
  shifted,
  asText,
  full,
  panel,
  short,
  hasWords,
  onBack,
  noteOffer,
  onBookmark,
  onSwitchSearch,
  onSwitchLists,
  onChooseView,
  onChooseDirection,
  onShiftPairs,
  onReadAsText,
  onSwitchFull,
  onFocusPages,
}: IssueToolbarProps) {
  const download = useDownloadIssue()
  const { title, rightToLeft: isRightToLeftTitle } = issue.publication
  const { name } = issueLabel(issue)
  const isComic = issue.kind === 'comic'

  return (
    <ReaderToolbar
      title={title}
      caption={name !== title && <IssueName issue={issue} textRole="caption" withStory />}
      bookmark={{
        label: bookmarkLabel(page, bookmarked),
        on: bookmarked,
        press: onBookmark,
      }}
      noteOffer={noteOffer}
      search={isComic ? null : { label: 'Search this issue', on: panel === 'search', press: onSwitchSearch }}
      lists={{
        label: 'Pages and bookmarks',
        word: 'Pages',
        on: panel === 'pages' || panel === 'bookmarks',
        press: onSwitchLists,
      }}
      download={issue.canDownload ? {
        label: download.isPending ? 'Downloading the file…' : 'Download the file',
        disabled: download.isPending,
        run: () => download.mutate(issue),
      } : null}
      full={full}
      onSwitchFull={onSwitchFull}
      onBack={onBack}
      short={short}
      hasWords={hasWords}
      renderView={entries => (
        <IssueViewPanel
          view={view}
          zoom={zoom}
          twoPages={twoPages}
          shifted={shifted}
          asText={asText}
          rightToLeft={isComic || isRightToLeftTitle || rightToLeft ? rightToLeft : null}
          entries={entries}
          onChoose={onChooseView}
          onShiftPairs={onShiftPairs}
          onReadAsText={onReadAsText}
          onChooseDirection={onChooseDirection}
          onDone={onFocusPages}
        />
      )}
    />
  )
}
