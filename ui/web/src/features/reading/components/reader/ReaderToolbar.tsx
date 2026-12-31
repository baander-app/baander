import type { MouseEvent } from 'react'
import { ArrowLeft, Bookmark, Download, Maximize2, Minimize, PanelRight, Search } from 'lucide-react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useDownloadIssue } from '../../api/hooks'
import type { IssueDetail } from '../../api/types'
import { issueLabel } from '../../lib/issue-label'
import type { ReaderView } from '../../stores/reader-view-store'
import { IssueName } from '../IssueName'
import { IconControl } from './IconControl'
import { PlaybackControl } from './PlaybackControl'
import type { PanelTab } from './ReaderPanel'
import { ViewMenu } from './ViewMenu'

const Names = styled.div`
  flex: 1;
  min-width: 0;
`

const Title = styled(ContentText)`
  overflow: hidden;
  margin: 0;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Issue = styled.p`
  ${textRole('caption')}
  overflow: hidden;
  margin: 0;
  color: var(--color-muted-foreground);
  text-overflow: ellipsis;
  white-space: nowrap;
`

interface ReaderToolbarProps {
  issue: IssueDetail
  /** The page that the bookmark concerns. */
  page: number
  bookmarked: boolean
  view: ReaderView
  rightToLeft: boolean
  twoPages: boolean
  shifted: boolean
  full: boolean
  panel: PanelTab | null
  /** Whether the download and full screen have to stand in the menu. */
  short: boolean
  onBack: () => void
  onBookmark: () => void
  onSwitchSearch: () => void
  onSwitchLists: (byKey: boolean) => void
  onChooseView: (choice: Partial<ReaderView>) => void
  onChooseDirection: (rightToLeft: boolean) => void
  onShiftPairs: () => void
  onSwitchFull: () => void
  onFocusPages: () => void
}

export function ReaderToolbar({
  issue,
  page,
  bookmarked,
  view,
  rightToLeft,
  twoPages,
  shifted,
  full,
  panel,
  short,
  onBack,
  onBookmark,
  onSwitchSearch,
  onSwitchLists,
  onChooseView,
  onChooseDirection,
  onShiftPairs,
  onSwitchFull,
  onFocusPages,
}: ReaderToolbarProps) {
  const download = useDownloadIssue()
  const { title, rightToLeft: isRightToLeftTitle } = issue.publication
  const { name } = issueLabel(issue)
  const isComic = issue.kind === 'comic'
  const downloading = {
    label: download.isPending ? 'Downloading the file…' : 'Download the file',
    disabled: download.isPending,
    run: () => download.mutate(issue),
  }
  const fullScreen = { label: full ? 'Leave full screen' : 'Full screen', run: onSwitchFull }
  const showsLists = panel === 'pages' || panel === 'bookmarks'

  return (
    <>
      <IconControl label="Back" onClick={onBack}>
        <ArrowLeft />
      </IconControl>
      <Names>
        <Title element="h1" textRole="body" text={title} />
        {name !== title && <Issue><IssueName issue={issue} textRole="caption" withStory /></Issue>}
      </Names>
      <PlaybackControl />
      <IconControl
        label={bookmarked ? `Remove the bookmark of page ${page}` : `Bookmark page ${page}`}
        on={bookmarked}
        onClick={onBookmark}
      >
        <Bookmark fill={bookmarked ? 'currentColor' : 'none'} />
      </IconControl>
      {!isComic && (
        <IconControl
          label="Search this issue"
          on={panel === 'search'}
          aria-expanded={panel === 'search'}
          onClick={onSwitchSearch}
        >
          <Search />
        </IconControl>
      )}
      <IconControl
        label="Pages and bookmarks"
        on={showsLists}
        aria-expanded={showsLists}
        onClick={({ detail }: MouseEvent) => onSwitchLists(detail === 0)}
      >
        <PanelRight />
      </IconControl>
      <ViewMenu
        view={view}
        twoPages={twoPages}
        shifted={shifted}
        rightToLeft={isComic || isRightToLeftTitle || rightToLeft ? rightToLeft : null}
        entries={short ? [...(issue.canDownload ? [downloading] : []), fullScreen] : []}
        onChoose={onChooseView}
        onShiftPairs={onShiftPairs}
        onChooseDirection={onChooseDirection}
        onDone={onFocusPages}
      />
      {!short && issue.canDownload && (
        <IconControl label={downloading.label} disabled={downloading.disabled} onClick={downloading.run}>
          <Download />
        </IconControl>
      )}
      {!short && (
        <IconControl label={fullScreen.label} onClick={fullScreen.run}>
          {full ? <Minimize /> : <Maximize2 />}
        </IconControl>
      )}
    </>
  )
}
